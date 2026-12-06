<?php

namespace App\Rag;

class VectorRepository {
    private \PDO $pdo;

    public function __construct(\PDO $pdo) {
        $this->pdo = $pdo;
    }

    public function saveDocument(string $content, string $source, array $embedding): int {
        $vectorString = '[' . implode(',', $embedding) . ']';
        
        $stmt = $this->pdo->prepare("
            INSERT INTO documents (content, source, embedding) 
            VALUES (:content, :source, :embedding)
        ");
        
        $stmt->execute([
            'content'   => $content,
            'source'    => $source,
            'embedding' => $vectorString
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function findSimilar(array $queryEmbedding, int $limit = 3): array {
        $vectorString = '[' . implode(',', $queryEmbedding) . ']';

        $stmt = $this->pdo->prepare("
            SELECT content, source, 1 - (embedding <=> :query_vector) AS similarity 
            FROM documents 
            ORDER BY embedding <=> :query_vector 
            LIMIT :limit
        ");
        
        $stmt->bindValue(':query_vector', $vectorString);
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->execute();
        
        $result = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        return is_array($result) ? $result : [];
    }
}
