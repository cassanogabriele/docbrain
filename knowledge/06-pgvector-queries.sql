-- PostgreSQL & pgvector — requêtes SQL optimisées (fiche technique FR)
-- Similarité cosinus : opérateur <=>  |  distance euclidienne L2 : opérateur <->

CREATE EXTENSION IF NOT EXISTS vector;

CREATE TABLE IF NOT EXISTS document_chunks (
    id          SERIAL PRIMARY KEY,
    content     TEXT NOT NULL,
    embedding   vector(768) NOT NULL,
    source      TEXT NULL,
    source_url  TEXT NULL,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- Index HNSW (cosinus). m = liens par noeud, ef_construction = largeur d'insertion.
CREATE INDEX IF NOT EXISTS document_chunks_embedding_hnsw_cosine
    ON document_chunks
    USING hnsw (embedding vector_cosine_ops)
    WITH (m = 16, ef_construction = 64);

-- Index IVFFlat (cosinus). lists ~= racine(N). Créer APRÈS insertion des données.
CREATE INDEX IF NOT EXISTS document_chunks_embedding_ivfflat_cosine
    ON document_chunks
    USING ivfflat (embedding vector_cosine_ops)
    WITH (lists = 100);

SET hnsw.ef_search = 100;
SET ivfflat.probes = 10;

-- Requête complète : similarité cosinus <=>, top_k = 3, seuil 0.70
SELECT
    id,
    content,
    source,
    embedding <=> :query_vector::vector        AS distance,
    1 - (embedding <=> :query_vector::vector)  AS similarity
FROM document_chunks
WHERE 1 - (embedding <=> :query_vector::vector) >= 0.70
ORDER BY embedding <=> :query_vector::vector ASC
LIMIT 3;

-- Requête complète : distance euclidienne L2 <->, top_k = 3
SELECT id, content, source, embedding <-> :query_vector::vector AS distance_l2
FROM document_chunks
ORDER BY embedding <-> :query_vector::vector ASC
LIMIT 3;

ANALYZE document_chunks;
