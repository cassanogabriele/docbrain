<?php

namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;

class WebPageScraper
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    /**
     * @return array{html: string, statusCode: int}
     */
    public function scrapeFull(string $url): array
    {
        if (!filter_var($url, \FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException(sprintf('L\'URL "%s" n\'est pas valide.', $url));
        }

        $response = $this->httpClient->request('GET', $url, [
            'headers' => [
                'User-Agent' => 'DocBrainCrawler/1.0',
                'Accept' => 'text/html,application/xhtml+xml',
            ],
        ]);

        $statusCode = $response->getStatusCode();
        if ($statusCode < 200 || $statusCode >= 300) {
            throw new \RuntimeException(sprintf('La requête a échoué avec le code HTTP %d.', $statusCode));
        }

        $html = $response->getContent();

        return [
            'html' => $html,
            'statusCode' => $statusCode,
        ];
    }

    /**
     * @return array{text: string, statusCode: int}
     */
    public function scrape(string $url): array
    {
        $result = $this->scrapeFull($url);

        return [
            'text' => $this->extractRelevantText($result['html']),
            'statusCode' => $result['statusCode'],
        ];
    }

    /**
     * Extrait les liens internes (<a href>) du HTML d'une page : même domaine
     * et situés dans le même chemin de documentation (répertoire de la page de
     * départ ou de ses descendants). Renvoie des URLs absolues, dédoublonnées.
     *
     * @return list<string>
     */
    public function extractInternalLinks(string $html, string $baseUrl): array
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8" ?>' . $html, \LIBXML_NOWARNING | \LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new \DOMXPath($document);
        $anchors = $xpath->query('//a[@href]');

        $baseParts = parse_url($baseUrl);
        $baseHost = is_array($baseParts) ? strtolower((string) ($baseParts['host'] ?? '')) : '';
        $basePath = is_array($baseParts) ? ($baseParts['path'] ?? '/') : '/';

        $links = [];
        $seen = [];

        if ($anchors !== false) {
            foreach ($anchors as $node) {
                $href = trim((string) $node->getAttribute('href'));
                if ($href === '') {
                    continue;
                }

                $absolute = $this->resolveUrl($href, $baseUrl);
                if ($absolute === null) {
                    continue;
                }

                $parts = parse_url($absolute);
                if (!is_array($parts)) {
                    continue;
                }

                $scheme = strtolower((string) ($parts['scheme'] ?? ''));
                if ($scheme !== 'http' && $scheme !== 'https') {
                    continue;
                }

                // Internal = même domaine
                $host = strtolower((string) ($parts['host'] ?? ''));
                if ($host !== $baseHost || $host === '') {
                    continue;
                }

                // Internal = chemin de documentation de la page de départ
                if (!$this->withinDocPath((string) ($parts['path'] ?? '/'), $basePath)) {
                    continue;
                }

                if (isset($seen[$absolute])) {
                    continue;
                }

                $seen[$absolute] = true;
                $links[] = $absolute;
            }
        }

        return $links;
    }

    /**
     * Résout un href (relatif ou absolu) en URL absolue, ou null si
     * non applicable (mailto, fragment, schemas non-HTTP).
     */
    private function resolveUrl(string $href, string $baseUrl): ?string
    {
        if ($href === '' || str_starts_with($href, '#') || str_starts_with($href, 'mailto:') || str_starts_with($href, 'tel:')) {
            return null;
        }

        if (preg_match('/^[a-zA-Z][a-zA-Z0-9+.\-]*:\/\//', $href)) {
            // Scheme absolu (http/https et autres)
            return $this->normalizeUrl($href);
        }

        if (str_starts_with($href, '//')) {
            // URL-relative : copie le schéma du document de base
            $baseParts = parse_url($baseUrl);
            $baseScheme = is_array($baseParts) ? (string) ($baseParts['scheme'] ?? 'https') : 'https';

            return $this->normalizeUrl($baseScheme . ':' . $href);
        }

        $baseParts = parse_url($baseUrl);
        if (!is_array($baseParts)) {
            return null;
        }

        $baseScheme = strtolower((string) ($baseParts['scheme'] ?? 'https'));
        $baseHost = (string) ($baseParts['host'] ?? '');
        $basePath = (string) ($baseParts['path'] ?? '/');

        // Le répertoire de la page de départ (ex. "/docs" pour "/docs/page").
        $baseDir = rtrim(dirname($basePath), '/') . '/';

        if (str_starts_with($href, '/')) {
            $path = $href;
        } else {
            // Relatif au répertoire de la page courante.
            $path = rtrim($baseDir, '/') . '/' . $href;
        }

        return $this->normalizeUrl($baseScheme . '://' . $baseHost . $path);
    }

    /**
     * Normalise une URL absolue : sans fragment, sans query vide.
     */
    private function normalizeUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }

        $host = strtolower((string) $parts['host']);
        if ($host === '') {
            return null;
        }

        $path = $parts['path'] ?? '/';
        $path = preg_replace('~/{2,}~', '/', $path) ?? $path;

        return rtrim($scheme . '://' . $host . $path, '/') ?: ($scheme . '://' . $host);
    }

    /**
     * Indique si le chemin d'un lien est dans le même arbre de documentation
     * que la page de départ :
     *  - page de départ à la racine du domaine → tout est in-scope ;
     *  - sinon, le lien est dans le répertoire de la page de départ (ou un
     *    de ses descendants), ou un ancêtre de ce répertoire (nav parent).
     */
    private function withinDocPath(string $path, string $basePath): bool
    {
        $path = '/' . ltrim(trim($path), '/');
        $basePath = '/' . ltrim(trim($basePath), '/');

        if ($basePath === '/') {
            return true;
        }

        // Répertoire de la page de départ (ex. "/docs" pour "/docs/page").
        $scopeDir = rtrim(dirname($basePath), '/');
        if ($scopeDir === '') {
            $scopeDir = '/';
        }

        if ($scopeDir === '/') {
            return true;
        }

        if (str_starts_with($path, $scopeDir . '/')) {
            return true;
        }
        if ($path === $scopeDir) {
            return true;
        }

        // Ancêtre du répertoire de documentation (navigation vers le parent).
        if (str_starts_with($scopeDir, $path . '/') && $path !== '/') {
            return true;
        }

        return false;
    }

    public function extractRelevantText(string $html): string
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8" ?>' . $html, \LIBXML_NOWARNING | \LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new \DOMXPath($document);
        $nodesToRemove = $xpath->query('//script|//style|//noscript|//header|//footer|//nav|//aside|//form|//svg');
        if ($nodesToRemove !== false) {
            foreach ($nodesToRemove as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        $candidates = $xpath->query('//main//p|//main//h1|//main//h2|//main//h3|//main//h4|//main//h5|//main//h6|//main//li|//article//p|//article//h1|//article//h2|//article//h3|//article//h4|//article//h5|//article//h6|//article//li');
        $parts = $this->collectText($candidates);

        if ($parts === []) {
            $fallback = $xpath->query('//body//p|//body//h1|//body//h2|//body//h3|//body//h4|//body//h5|//body//h6|//body//li');
            $parts = $this->collectText($fallback);
        }

        if ($parts === []) {
            $body = $document->getElementsByTagName('body')->item(0);
            $raw = $body?->textContent ?? strip_tags($html);
            $normalized = $this->normalizeWhitespace($raw);

            return $normalized;
        }

        return implode("\n\n", $parts);
    }

    /**
     * @param \DOMNodeList<\DOMNode>|false $nodes
     *
     * @return list<string>
     */
    private function collectText(\DOMNodeList|false $nodes): array
    {
        if ($nodes === false) {
            return [];
        }

        $parts = [];
        $seen = [];

        foreach ($nodes as $node) {
            $text = $this->normalizeWhitespace($node->textContent ?? '');
            if ($text === '' || mb_strlen($text) < 2) {
                continue;
            }

            $key = mb_strtolower($text);
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $parts[] = $text;
        }

        return $parts;
    }

    private function normalizeWhitespace(string $text): string
    {
        $text = html_entity_decode($text, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s*\n\s*/u', "\n", $text) ?? $text;
        $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;

        return trim($text);
    }
}
