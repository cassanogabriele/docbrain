<?php

namespace App\EventListener;

use App\Security\AdminAuth;
use App\Security\UserAuth;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Garde-fou d'accès administration :
 *  - routes API protégées (ingéstion, gestion des sources, crawl) : bloquées
 *    avec 401 si la session admin n'est pas active ;
 *  - pages /admin : redirigées vers /admin/login si non authentifié.
 *
 * Priorité 20 : exécutée après le RouterListener (32), donc _route disponible.
 */
class AdminGuardListener implements EventSubscriberInterface
{
    /** Routes API sensibles (ingéstion, gestion des sources, crawl, suppression). */
    private const PROTECTED_API_ROUTES = [
        // ingestion
        'api_rag_ingest',
        'api_rag_ingest_url',
        // crawl
        'api_rag_crawl',
        'api_rag_crawl_status',
        // gestion des sources
        'api_rag_sources_list',
        'api_rag_sources_delete',
        'api_rag_source_delete',
        // administration base
        'api_setup_db',
    ];

    /** Chemins d'administration accessibles sans session (login / logout / probe statut). */
    private const PUBLIC_ADMIN_PATHS = [
        '/admin/login',
        '/admin/logout',
        '/admin/session',
    ];

    public function __construct(private readonly AdminAuth $adminAuth, private readonly UserAuth $userAuth)
    {
    }

    private function isAdmin(): bool
    {
        if ($this->adminAuth->isAuthenticated()) {
            return true;
        }

        $user = $this->userAuth->currentUser();
        return $this->userAuth->hasRole($user, 'ROLE_ADMIN');
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 20],
            KernelEvents::EXCEPTION => ['onKernelException', 20],
        ];
    }

    /**
     * Une route d'API protégée inconnue (ex. /api/admin/...) ne doit pas
     * répondre 404 à un visiteur non authentifié : on renvoie 401/403 JSON.
     */
    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        if (!$event->getThrowable() instanceof NotFoundHttpException) {
            return;
        }

        $request = $event->getRequest();
        $path = $request->getPathInfo();
        $route = $request->attributes->get('_route');

        if (!$this->isProtectedApiPath($path, is_string($route) ? $route : null)) {
            return;
        }
        if ($this->isAdmin()) {
            return;
        }

        $event->setResponse(new JsonResponse([
            'success' => false,
            'error' => 'Accès non autorisé : veuillez vous connecter sur /admin/login.',
            'login' => true,
        ], JsonResponse::HTTP_UNAUTHORIZED));
    }

    private function isProtectedApiPath(string $path, ?string $route = null): bool
    {
        if ($route !== null && in_array($route, self::PROTECTED_API_ROUTES, true)) {
            return true;
        }
        if ($path === '/api/admin' || str_starts_with($path, '/api/admin/')) {
            return true;
        }
        return false;
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        $path = $request->getPathInfo();

        // API protégées (ingestion, crawl, suppression, gestion sources) :
        // HTTP 401/403 JSON si non authentifié. Inclut /api/admin/* + routes api_rag_* sensibles.
        $isProtectedApi = $this->isProtectedApiPath(
            $path,
            is_string($route) ? $route : null
        );

        if ($isProtectedApi) {
            if (!$this->isAdmin()) {
                $event->setResponse(new JsonResponse([
                    'success' => false,
                    'error' => 'Accès non autorisé : veuillez vous connecter sur /admin/login.',
                    'login' => true,
                ], JsonResponse::HTTP_UNAUTHORIZED));
            }
            return;
        }

        // /admin + /admin.html + pages d'administration : rediriger proprement vers /admin/login
        // si non authentifié (sauf écran de connexion et déconnexion).
        $isAdminArea = $path === '/admin'
            || $path === '/admin.html'
            || str_starts_with($path, '/admin/');
        $isPublicAdminPath = in_array($path, self::PUBLIC_ADMIN_PATHS, true);

        if ($isAdminArea && !$isPublicAdminPath && !$this->isAdmin()) {
            $event->setResponse(new RedirectResponse('/admin/login'));
        }
    }
}
