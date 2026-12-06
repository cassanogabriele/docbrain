<?php

namespace App\Rag;

/**
 * Découpage Markdown « intelligent » pour le pipeline RAG DocBrain.
 *
 * Règles :
 *  - découpe par sections (#, ##, ###) sans jamais couper dans un fence
 *    ``` ou ~~~ (les blocs de code sont ATOMIQUES) ;
 *  - taille cible ~600–900 caractères, avec un léger chevauchement de prose
 *    (jamais de duplication d'un bloc de code) ;
 *  - les petites sections voisines sont regroupées dans la limite max ;
 *  - un bloc de code plus long que la limite reste entier (jamais tronqué).
 *
 * Le contenu retourné inclut les titres de section afin que l'embedding et
 * l'extrait de source restent contextualisés.
 */
final class MarkdownChunker
{
    public const DEFAULT_MIN_CHARS = 600;
    public const DEFAULT_MAX_CHARS = 900;
    public const DEFAULT_OVERLAP_CHARS = 120;

    /**
     * @return list<string>
     */
    public static function chunk(
        string $markdown,
        int $minChars = self::DEFAULT_MIN_CHARS,
        int $maxChars = self::DEFAULT_MAX_CHARS,
        int $overlapChars = self::DEFAULT_OVERLAP_CHARS
    ): array {
        $markdown = self::normalize($markdown);
        if ($markdown === '') {
            return [];
        }

        $maxChars = max(200, $maxChars);
        $minChars = max(0, min($minChars, $maxChars));
        $overlapChars = max(0, min($overlapChars, intdiv($maxChars, 3)));

        $sections = self::splitSections($markdown);
        $chunks = [];
        $buffer = '';

        foreach ($sections as $section) {
            $section = trim($section);
            if ($section === '') {
                continue;
            }

            $length = mb_strlen($section);

            // Section courte : on la regroupe avec la précédente si possible.
            if ($length <= $maxChars) {
                if ($buffer !== '' && mb_strlen($buffer) + 2 + $length <= $maxChars) {
                    $buffer .= "\n\n" . $section;
                } else {
                    if ($buffer !== '') {
                        $chunks[] = $buffer;
                    }
                    $buffer = $section;
                }
                continue;
            }

            // Section longue : on vide le tampon puis on découpe en blocs.
            if ($buffer !== '') {
                $chunks[] = $buffer;
                $buffer = '';
            }

            foreach (self::chunkSection($section, $maxChars, $overlapChars) as $part) {
                $chunks[] = $part;
            }
        }

        if ($buffer !== '') {
            $chunks[] = $buffer;
        }

        $chunks = self::mergeSmallChunks($chunks, $minChars, $maxChars);

        // Nettoyage final + dédoublonnage exact.
        $result = [];
        $seen = [];
        foreach ($chunks as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '') {
                continue;
            }
            $key = sha1($chunk);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $result[] = $chunk;
        }

        return $result;
    }

    /** Titre lisible d'une fiche : premier H1/H2, sinon première ligne, sinon fallback. */
    public static function extractTitle(string $markdown, ?string $fallback = null): ?string
    {
        if (preg_match('/^\s{0,3}#\s+(.+?)\s*#*\s*$/mu', $markdown, $m) === 1) {
            $title = trim($m[1]);
            if ($title !== '') {
                return $title;
            }
        }
        if (preg_match('/^\s{0,3}#{1,6}\s+(.+?)\s*#*\s*$/mu', $markdown, $m) === 1) {
            $title = trim($m[1]);
            if ($title !== '') {
                return $title;
            }
        }

        if ($fallback !== null && trim($fallback) !== '') {
            return trim($fallback);
        }

        foreach (preg_split('/\R/u', $markdown) ?: [] as $line) {
            $line = trim((string) preg_replace('/^#{1,6}\s+/', '', trim($line)));
            if ($line !== '') {
                return mb_strlen($line) > 120 ? mb_substr($line, 0, 119) . '…' : $line;
            }
        }

        return null;
    }

    /** Catégorie/langage dominant (Symfony, PHP, SQL, JS, Linux…). */
    public static function detectCategory(string $text, ?string $source = null): string
    {
        $haystack = mb_strtolower(($source ?? '') . "\n" . $text);

        $checks = [
            'Symfony' => ['symfony', 'doctrine', 'querybuilder', 'entitymanager', 'repository', 'phpunit', 'twig'],
            'Laravel' => ['laravel', 'eloquent', 'artisan'],
            'SQL' => ['postgresql', 'pgvector', 'mysql', 'sqlstate', 'select ', 'insert ', 'update ', 'delete ', ' join ', 'doctrine dbal'],
            'PHP' => ['<?php', 'namespace ', 'public function', 'private function', 'protected function', ' php '],
            'JavaScript' => ['javascript', 'typescript', 'react', 'node.js', 'npm ', 'const ', 'let ', '=>', 'jsx'],
            'Linux' => ['linux', 'nginx', 'php-fpm', 'systemd', 'bash', 'ubuntu', 'debian', 'cloudpanel', 'ssh '],
            'CSS' => ['stylesheet', 'flexbox', 'grid-template', ' css ', 'scss'],
            'Python' => ['python', 'django', 'flask', 'pip install'],
        ];

        $scores = [];
        foreach ($checks as $category => $keywords) {
            $score = 0;
            foreach ($keywords as $keyword) {
                if ($keyword !== '' && str_contains($haystack, $keyword)) {
                    $score++;
                }
            }
            if ($score > 0) {
                $scores[$category] = $score;
            }
        }

        if ($scores === []) {
            return 'Général';
        }

        arsort($scores);

        return (string) array_key_first($scores);
    }

    private static function normalize(string $markdown): string
    {
        $markdown = preg_replace('/^\xEF\xBB\xBF/', '', $markdown) ?? $markdown;
        $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);

        return trim($markdown);
    }

    /**
     * Sections Markdown sur #/##/### (fences ignorés).
     *
     * @return list<string>
     */
    private static function splitSections(string $markdown): array
    {
        $lines = explode("\n", $markdown);
        $sections = [];
        $current = [];
        $fence = null;

        foreach ($lines as $line) {
            if ($fence === null && preg_match('/^\s*(`{3,}|~{3,})/', $line, $m) === 1) {
                $fence = $m[1][0];
            } elseif ($fence !== null && preg_match('/^\s*' . preg_quote($fence, '/') . '{3,}\s*$/', $line) === 1) {
                $fence = null;
            } elseif ($fence === null && preg_match('/^\s{0,3}#{1,3}\s+\S/', $line) === 1 && $current !== []) {
                $sections[] = implode("\n", $current);
                $current = [];
            }

            $current[] = $line;
        }

        if ($current !== []) {
            $sections[] = implode("\n", $current);
        }

        return $sections;
    }

    /**
     * Blocs atomiques d'une section : les fences sont des blocs de code
     * insécables, le reste est découpé sur les lignes vides.
     *
     * @return list<array{text: string, code: bool}>
     */
    private static function splitBlocks(string $section): array
    {
        $lines = explode("\n", $section);
        $blocks = [];
        $current = [];
        $fence = null;

        $flushProse = static function () use (&$blocks, &$current): void {
            if ($current !== []) {
                $blocks[] = ['text' => implode("\n", $current), 'code' => false];
                $current = [];
            }
        };

        foreach ($lines as $line) {
            if ($fence === null) {
                if (preg_match('/^\s*(`{3,}|~{3,})/', $line, $m) === 1) {
                    $flushProse();
                    $fence = $m[1][0];
                    $current[] = $line;
                    continue;
                }
                if (trim($line) === '') {
                    $flushProse();
                    continue;
                }
                $current[] = $line;
                continue;
            }

            $current[] = $line;
            if (preg_match('/^\s*' . preg_quote($fence, '/') . '{3,}\s*$/', $line) === 1) {
                $blocks[] = ['text' => implode("\n", $current), 'code' => true];
                $current = [];
                $fence = null;
            }
        }

        if ($current !== []) {
            $blocks[] = ['text' => implode("\n", $current), 'code' => $fence !== null];
        }

        return $blocks;
    }

    /**
     * @return list<string>
     */
    private static function chunkSection(string $section, int $maxChars, int $overlapChars): array
    {
        $blocks = self::splitBlocks($section);
        $pieces = [];

        foreach ($blocks as $block) {
            $text = trim($block['text']);
            if ($text === '') {
                continue;
            }
            if (!$block['code'] && mb_strlen($text) > $maxChars) {
                foreach (self::splitText($text, $maxChars) as $piece) {
                    $pieces[] = ['text' => $piece, 'code' => false];
                }
                continue;
            }
            $pieces[] = ['text' => $text, 'code' => $block['code']];
        }

        $chunks = [];
        $current = '';

        foreach ($pieces as $piece) {
            $text = $piece['text'];
            $isCode = $piece['code'];

            // Bloc de code insécable plus grand que la limite : chunk dédié.
            if ($isCode && mb_strlen($text) > $maxChars) {
                if ($current !== '') {
                    $chunks[] = $current;
                    $current = '';
                }
                $chunks[] = $text;
                continue;
            }

            if ($current === '') {
                $current = $text;
                continue;
            }

            if (mb_strlen($current) + 2 + mb_strlen($text) <= $maxChars) {
                $current .= "\n\n" . $text;
                continue;
            }

            $chunks[] = $current;
            $carry = $overlapChars > 0 ? self::overlapTail($current, $overlapChars) : '';
            $current = $carry !== '' ? $carry . "\n\n" . $text : $text;

            if (mb_strlen($current) > $maxChars) {
                // Le chevauchement ne doit pas faire déborder : on le retire.
                $current = $text;
            }
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /**
     * Queue de prose du chunk précédent (jamais un bloc de code), pour un
     * léger chevauchement. Retourne '' si le chunk se termine par du code.
     */
    private static function overlapTail(string $chunk, int $maxChars): string
    {
        $blocks = self::splitBlocks($chunk);
        $last = $blocks === [] ? null : $blocks[count($blocks) - 1];
        if ($last === null || $last['code']) {
            return '';
        }

        $text = trim($last['text']);
        if ($text === '') {
            return '';
        }

        if (mb_strlen($text) > $maxChars) {
            $text = mb_substr($text, -$maxChars);
            $space = mb_strpos($text, ' ');
            if ($space !== false && $space > 0) {
                $text = mb_substr($text, $space + 1);
            }
        }

        return trim($text);
    }

    /**
     * @return list<string>
     */
    private static function splitText(string $text, int $maxChars): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }
        if (mb_strlen($text) <= $maxChars) {
            return [$text];
        }

        $sentences = preg_split('/(?<=[.!?…])\s+/u', $text) ?: [$text];
        $parts = [];
        $current = '';

        foreach ($sentences as $sentence) {
            $sentence = trim($sentence);
            if ($sentence === '') {
                continue;
            }

            if (mb_strlen($sentence) > $maxChars) {
                if ($current !== '') {
                    $parts[] = $current;
                    $current = '';
                }
                foreach (self::splitByWords($sentence, $maxChars) as $wordChunk) {
                    $parts[] = $wordChunk;
                }
                continue;
            }

            $candidate = $current === '' ? $sentence : $current . ' ' . $sentence;
            if (mb_strlen($candidate) <= $maxChars) {
                $current = $candidate;
            } else {
                if ($current !== '') {
                    $parts[] = $current;
                }
                $current = $sentence;
            }
        }

        if ($current !== '') {
            $parts[] = $current;
        }

        return $parts;
    }

    /**
     * @return list<string>
     */
    private static function splitByWords(string $text, int $maxChars): array
    {
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $parts = [];
        $current = '';

        foreach ($words as $word) {
            $candidate = $current === '' ? $word : $current . ' ' . $word;
            if (mb_strlen($candidate) <= $maxChars) {
                $current = $candidate;
                continue;
            }
            if ($current !== '') {
                $parts[] = $current;
            }
            $current = $word;
        }

        if ($current !== '') {
            $parts[] = $current;
        }

        return $parts;
    }

    /**
     * Fusionne un chunk isolé trop court avec le précédent quand ça reste
     * sous la taille maximale (évite les micro-chunks de fin de section).
     *
     * @param list<string> $chunks
     * @return list<string>
     */
    private static function mergeSmallChunks(array $chunks, int $minChars, int $maxChars): array
    {
        if ($minChars <= 0 || count($chunks) < 2) {
            return array_values($chunks);
        }

        $result = [];
        foreach ($chunks as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '') {
                continue;
            }

            if ($result === []) {
                $result[] = $chunk;
                continue;
            }

            $lastIndex = count($result) - 1;
            if (
                mb_strlen($chunk) < $minChars
                && mb_strlen($result[$lastIndex]) + 2 + mb_strlen($chunk) <= $maxChars
            ) {
                $result[$lastIndex] .= "\n\n" . $chunk;
                continue;
            }

            $result[] = $chunk;
        }

        return $result;
    }
}
