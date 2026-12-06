<?php

namespace App\Rag;

/**
 * Compatibilité : le découpage est désormais assuré par MarkdownChunker
 * (sections #/##/###, blocs de code atomiques, cible 600–900 caractères,
 * léger chevauchement). Les paramètres historiques (taille en mots) sont
 * conservés dans la signature mais ne sont plus utilisés.
 */
class DocumentChunker
{
    private int $chunkSize;
    private int $overlap;

    public function __construct(int $chunkSize = 500, int $overlap = 50)
    {
        $this->chunkSize = $chunkSize;
        $this->overlap = $overlap;
    }

    /**
     * @return list<string>
     */
    public function chunk(string $text): array
    {
        return MarkdownChunker::chunk($text);
    }
}
