<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Crawler de documentation : aspire la page de départ, extrait les liens
 * internes du même domaine/chemin de documentation, et ingère chaque page
 * unique dans la base vectorielle. Progression persistée dans un fichier
 * JSON consultable via GET /api/rag/crawl-status.
 */
class WebCrawlerService
{
    /** Racine des fichiers de progression des crawls en cours/terminés. */
    private string $progressDir;

    public function __construct(
        private readonly WebPageScraper $scraper,
        private readonly DocumentIngestionService $ingestionService,
        #[Autowire('%kernel.project_dir%')] string $projectDir = '',
    ) {
        $this->progressDir = rtrim($projectDir, '/') . '/var/data/crawl';
    }

    /**
     * Lance le crawl. Renvoie les informations du crawl effectué
     * (pages visitées, chunks ingérés, progression).
     *
     * @return array{job_id: string, url: string, max_pages: int, status: string, message: string, pages_visited: int, total_chunks: int, pages: list<string>}
     */
    public function crawl(string $url, int $maxPages = 5, ?string $jobId = null): array
    {
        $jobId = is_string($jobId) && trim($jobId) !== '' ? trim($jobId) : bin2hex(random_bytes(8));
        $progressFile = $this->progressFilePath($jobId);

        $this->writeProgress($progressFile, $jobId, [
            'status' => 'running',
            'message' => sprintf('Récupération de la page de départ : %s', $url),
            'pages_visited' => 0,
            'total_chunks' => 0,
            'pages' => [],
        ]);

        $queue = [$url];
        $visited = [];
        $pages = [];
        $errors = [];
        $chunksTotal = 0;

        while ($queue !== [] && count($visited) < $maxPages) {
            $current = (string) array_shift($queue);

            if (isset($visited[$current])) {
                continue;
            }
            $visited[$current] = true;
            $pages[] = $current;

            $this->writeProgress($progressFile, $jobId, [
                'status' => 'running',
                'message' => sprintf('Crawl en cours : page %d/%d — %s', count($visited), $maxPages, $current),
                'pages_visited' => count($visited),
                'current_page' => $current,
                'total_chunks' => $chunksTotal,
                'pages' => array_values($pages),
            ]);

            try {
                $result = $this->scraper->scrapeFull($current);
                $html = $result['html'];

                $text = $this->scraper->extractRelevantText($html);
                if ($text !== '') {
                    $chunksTotal += $this->ingestionService->ingestText($text, $current);
                }

                $links = $this->scraper->extractInternalLinks($html, $current);
            } catch (\Throwable $e) {
                // Une page qui échoue n'empêche pas le reste du crawl.
                $errors[] = sprintf('%s — %s', $current, $e->getMessage());
                $this->writeProgress($progressFile, $jobId, [
                    'status' => 'error',
                    'message' => sprintf('Échec du crawl de « %s » : %s', $current, $e->getMessage()),
                    'pages_visited' => count($visited),
                    'total_chunks' => $chunksTotal,
                    'pages' => array_values($pages),
                    'error_page' => $current,
                    'errors' => $errors,
                ]);
                continue;
            }

            foreach ($links as $link) {
                if (isset($visited[$link]) || in_array($link, $queue, true)) {
                    continue;
                }
                $queue[] = $link;
            }
        }

        $message = sprintf('Crawl terminé : %d page(s) traitée(s), %d chunk(s) indexé(s).', count($visited), $chunksTotal);
        if ($errors !== []) {
            $message .= ' Échecs : ' . implode(' ; ', array_slice($errors, 0, 5));
        }

        $this->writeProgress($progressFile, $jobId, [
            'status' => 'done',
            'message' => $message,
            'pages_visited' => count($visited),
            'total_chunks' => $chunksTotal,
            'pages' => array_values($pages),
            'errors' => $errors,
        ]);

        return [
            'job_id' => $jobId,
            'url' => $url,
            'max_pages' => $maxPages,
            'status' => 'done',
            'message' => $message,
            'pages_visited' => count($visited),
            'total_chunks' => $chunksTotal,
            'pages' => array_values($pages),
            'errors' => $errors,
        ];
    }

    /**
     * Lit la progression d'un job de crawl (null si inconnu).
     *
     * @return array<string, mixed>|null
     */
    public function readProgress(string $jobId): ?array
    {
        $path = $this->progressFilePath($jobId);
        if (!is_file($path)) {
            return null;
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            return null;
        }

        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    /** @return list<array<string, mixed>> */
    public function listJobs(): array
    {
        $jobs = [];
        if (!is_dir($this->progressDir)) {
            return $jobs;
        }

        foreach (glob($this->progressDir . '/crawl_*.json') ?: [] as $file) {
            $raw = file_get_contents($file);
            $data = $raw === false ? null : json_decode($raw, true);
            if (is_array($data)) {
                $jobs[] = $data;
            }
        }

        return $jobs;
    }

    private function progressFilePath(string $jobId): string
    {
        return $this->progressDir . '/crawl_' . $jobId . '.json';
    }

    private function writeProgress(string $path, string $jobId, array $data): void
    {
        $data['job_id'] = $jobId;
        $data['updated_at'] = (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM);

        if (!is_dir($this->progressDir)) {
            @mkdir($this->progressDir, 0777, true);
        }

        $tmp = $path . '.tmp.' . uniqid('', true);
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        file_put_contents($tmp, $encoded !== false ? $encoded : '{}');
        rename($tmp, $path);
    }
}
