<?php

namespace App\Controller\Api;

use App\Rag\RagService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/rag', name: 'api_rag_')]
class RagController extends AbstractController
{
    private RagService $ragService;

    public function __construct(RagService $ragService)
    {
        $this->ragService = $ragService;
    }

    #[Route('/query', name: 'query', methods: ['POST'])]
    public function query(Request $request): JsonResponse
    {
        // Génération Ollama longue : autoriser jusqu'à 180 s d'exécution PHP.
        set_time_limit(180);

        $data = json_decode($request->getContent(), true);
        $userQuery = $data['query'] ?? null;

        if (!$userQuery) {
            return $this->json(['error' => 'Le champ "query" est obligatoire.'], 400);
        }

        try {
            $result = $this->ragService->query($userQuery);
            return $this->json([
                'success' => true,
                'data' => $result
            ]);
        } catch (\Exception $e) {
            return $this->json([
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
}
