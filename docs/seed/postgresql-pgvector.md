# Requêtes SQL pgvector

Fiche technique **PostgreSQL & pgvector** : stockage de vecteurs d'embeddings dans PostgreSQL 16,
indexation **HNSW** et **IVFFlat**, opérateurs de distance **`<=>`** (similarité cosinus), **`<->`** (distance
euclidienne L2), **`<#>`** (produit scalaire négatif), et **requêtes SQL complètes**.

## PostgreSQL & pgvector : installation et schéma

pgvector est une extension PostgreSQL qui ajoute le type `vector`. Sur PostgreSQL 16 :

```sql
-- Activer l'extension (une seule fois par base)
CREATE EXTENSION IF NOT EXISTS vector;

-- Table de stockage des chunks avec embedding vector(768) (nomic-embed-text = 768 dimensions)
CREATE TABLE IF NOT EXISTS document_chunks (
    id          SERIAL PRIMARY KEY,
    content     TEXT NOT NULL,
    embedding   vector(768) NOT NULL,
    source      TEXT NULL,
    source_url  TEXT NULL,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
```

Insérer un vecteur :

```sql
INSERT INTO document_chunks (content, embedding, source, source_url)
VALUES (
    'PostgreSQL 16 avec pgvector : type vector, index HNSW et IVFFlat.',
    '[0.0123, -0.0456, 0.0789, 0.0011]'::vector,   -- exemple tronqué ; 768 dimensions réelles
    'PostgreSQL & pgvector',
    NULL
);
```

## Requêtes SQL pgvector : opérateurs de distance

pgvector expose trois opérateurs binaires ; plus la distance est petite, plus les vecteurs sont proches.

| Opérateur | Nom | Formule | Distance idéale | Classe d'opérateur index |
|-----------|-----|---------|-----------------|--------------------------|
| `<=>` | similarité cosinus (distance cosinus) | `1 - (a·b)/(‖a‖‖b‖)` | `0` = identiques | `vector_cosine_ops` |
| `<->` | distance euclidienne **L2** | `√Σ(aᵢ-bᵢ)²` | `0` = identiques | `vector_l2_ops` |
| `<#>` | produit scalaire négatif | `-(a·b)` | plus petit = plus proche | `vector_ip_ops` |

La **similarité cosinus** (0-1) se déduit de `<=>` : `similarité = 1 - (embedding <=> requête)`.

### Requête SQL complète : similarité cosinus `<=>`, top_k = 3

```sql
SELECT
    id,
    content,
    source,
    source_url,
    embedding <=> $1::vector AS distance,                    -- distance cosinus
    1 - (embedding <=> $1::vector) AS similarity             -- similarité cosinus (0-1)
FROM document_chunks
ORDER BY embedding <=> $1::vector ASC                        -- plus proche d'abord
LIMIT 3;                                                     -- top_k = 3
```

### Requête SQL complète : distance euclidienne L2 `<->`, top_k = 3

```sql
SELECT
    id,
    content,
    source,
    embedding <-> $1::vector AS distance_l2                  -- distance euclidienne L2
FROM document_chunks
ORDER BY embedding <-> $1::vector ASC
LIMIT 3;
```

### Requête SQL complète : produit scalaire `<#>`

```sql
SELECT id, content, embedding <#> $1::vector AS neg_inner_product
FROM document_chunks
ORDER BY embedding <#> $1::vector ASC
LIMIT 3;
```

### Filtrer par seuil de similarité (anti-hallucination)

```sql
SELECT id, content, source, 1 - (embedding <=> $1::vector) AS similarity
FROM document_chunks
WHERE 1 - (embedding <=> $1::vector) >= 0.70                 -- seuil de similarité minimum
ORDER BY embedding <=> $1::vector ASC
LIMIT 3;
```

## Index HNSW (Hierarchical Navigable Small World)

HNSW construit un graphe multicouche navigable. **Rapide en recherche**, sans phase d'entraînement,
mais consomme plus de mémoire. `m` = nombre de liens par nœud, `ef_construction` = largeur de
recherche à l'insertion, `ef_search` = largeur de recherche au requêtage (recall vs vitesse).

```sql
-- Index HNSW pour la similarité cosinus
CREATE INDEX IF NOT EXISTS document_chunks_embedding_hnsw_cosine
    ON document_chunks
    USING hnsw (embedding vector_cosine_ops)
    WITH (m = 16, ef_construction = 64);

-- Index HNSW pour la distance L2
CREATE INDEX IF NOT EXISTS document_chunks_embedding_hnsw_l2
    ON document_chunks
    USING hnsw (embedding vector_l2_ops)
    WITH (m = 16, ef_construction = 64);

-- Réglage runtime du recall (par session ou par requête)
SET hnsw.ef_search = 100;
```

## Index IVFFlat (Inverted File Flat)

IVFFlat partitionne les vecteurs en `lists` clusters (k-means). Plus rapide à construire et moins
gourmand en mémoire que HNSW, mais **nécessite** un `VACUUM`/`ANALYZE` et un `ivfflat.probes`
adapté ; il est recommandé d'avoir déjà des données avant de créer l'index. Règle : `lists ≈ √N`.

```sql
-- Index IVFFlat pour la similarité cosinus
CREATE INDEX IF NOT EXISTS document_chunks_embedding_ivfflat_cosine
    ON document_chunks
    USING ivfflat (embedding vector_cosine_ops)
    WITH (lists = 100);

-- Index IVFFlat pour la distance L2
CREATE INDEX IF NOT EXISTS document_chunks_embedding_ivfflat_l2
    ON document_chunks
    USING ivfflat (embedding vector_l2_ops)
    WITH (lists = 100);

-- Nombre de clusters sondés à la recherche (recall vs vitesse)
SET ivfflat.probes = 10;

ANALYZE document_chunks;
```

## Exemple complet PHP 8 + PDO : recherche sémantique pgvector (cosinus `<=>`, top_k = 3)

```php
<?php
declare(strict_types=1);

$pdo = new PDO(
    'pgsql:host=127.0.0.1;port=5432;dbname=rag_db',
    'rag_user',
    'rag_password',
    [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,   // requêtes préparées natives
    ]
);

/** @param list<float> $queryEmbedding Vecteur de la question (768 dimensions). */
function semanticSearch(PDO $pdo, array $queryEmbedding, int $topK = 3, float $minSimilarity = 0.70): array
{
    $vector = '[' . implode(',', array_map(
        static fn ($v): string => (string) (0 + (float) $v),
        $queryEmbedding
    )) . ']';

    // Requête préparée : aucune concaténation de valeurs dans le SQL.
    $sql = <<<'SQL'
        SELECT
            id,
            content,
            source,
            source_url,
            embedding <=> CAST(:query_vector AS vector) AS distance,
            1 - (embedding <=> CAST(:query_vector AS vector)) AS similarity
        FROM document_chunks
        WHERE 1 - (embedding <=> CAST(:query_vector AS vector)) >= :min_similarity
        ORDER BY embedding <=> CAST(:query_vector AS vector) ASC
        LIMIT :top_k
    SQL;

    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(':query_vector', $vector, PDO::PARAM_STR);
    $stmt->bindValue(':min_similarity', $minSimilarity, PDO::PARAM_STR);
    $stmt->bindValue(':top_k', $topK, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll();
}

// $queryVector = embedding('Requêtes SQL pgvector'); // appel Ollama /api/embeddings
// $chunks = semanticSearch($pdo, $queryVector, topK: 3, minSimilarity: 0.70);
```

## PostgreSQL & pgvector : maintenance

```sql
-- Statistiques pour que le planificateur choisisse l'index
ANALYZE document_chunks;

-- Reconstruire un index sans verrouiller les écritures
REINDEX INDEX CONCURRENTLY document_chunks_embedding_hnsw_cosine;

-- Taille réelle
SELECT pg_size_pretty(pg_relation_size('document_chunks_embedding_hnsw_cosine')) AS taille_index;
```
