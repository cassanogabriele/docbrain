<?php

namespace App\Controller;

use App\Security\AdminAuth;
use App\Security\UserAuth;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdminController extends AbstractController
{
    public function __construct(private readonly AdminAuth $adminAuth, private readonly UserAuth $userAuth)
    {
    }

    private function isAdmin(): bool
    {
        return $this->adminAuth->isAuthenticated()
            || $this->userAuth->hasRole($this->userAuth->currentUser(), 'ROLE_ADMIN');
    }

    private function adminPage(): Response
    {
        $html = file_get_contents(dirname(__DIR__, 2) . '/templates/admin.html');

        return new Response(
            is_string($html) ? $html : '',
            Response::HTTP_OK,
            ['Content-Type' => 'text/html; charset=utf-8']
        );
    }

    /** Lit user/password depuis le corps du POST (form-encodé ou JSON). */
    private static function readCredentials(Request $request): array
    {
        $data = [];
        $contentType = (string) $request->headers->get('Content-Type', '');
        if (str_contains($contentType, 'json')) {
            $json = json_decode($request->getContent(), true);
            if (is_array($json)) {
                $data = $json;
            }
        }
        $form = $request->request->all();

        return [
            'user' => (string) ($data['user'] ?? $form['user'] ?? ''),
            'password' => (string) ($data['password'] ?? $form['password'] ?? ''),
        ];
    }

    #[Route('/admin', name: 'admin_index', methods: ['GET'])]
    public function index(): Response
    {
        // Non authentifié : rediriger proprement vers /admin/login.
        if (!$this->isAdmin()) {
            return new RedirectResponse('/admin/login');
        }

        return $this->adminPage();
    }

    #[Route('/admin.html', name: 'admin_index_html', methods: ['GET'])]
    public function indexHtml(): Response
    {
        // Non authentifié : rediriger proprement vers /admin/login.
        if (!$this->isAdmin()) {
            return new RedirectResponse('/admin/login');
        }

        return $this->adminPage();
    }

    #[Route('/admin/login', name: 'admin_login_page', methods: ['GET'])]
    public function loginPage(): Response
    {
        // Déjà connecté : aller directement au tableau de bord.
        if ($this->isAdmin()) {
            return new RedirectResponse('/admin');
        }

        // Vraie page de connexion propre (thème sombre DocBrain).
        $html = file_get_contents(dirname(__DIR__, 2) . '/templates/login.html');

        return new Response(
            is_string($html) ? $html : '',
            Response::HTTP_OK,
            ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']
        );
    }

    #[Route('/admin/login', name: 'admin_login_post', methods: ['POST'])]
    public function login(Request $request): Response
    {
        $credentials = self::readCredentials($request);

        if ($this->adminAuth->login($credentials['user'], $credentials['password'])) {
            return new RedirectResponse('/admin');
        }

        return new RedirectResponse('/admin/login?login_error=1');
    }

    #[Route('/admin/logout', name: 'admin_logout', methods: ['GET'])]
    public function logout(): Response
    {
        $this->adminAuth->logout();

        return new RedirectResponse('/admin/login');
    }

    /** Probe statut admin (utilisé par le front pour afficher le bouton Dashboard Admin). */
    #[Route('/admin/session', name: 'admin_session_status', methods: ['GET'])]
    public function sessionStatus(): Response
    {
        return $this->json([
            'authenticated' => $this->isAdmin(),
            'admin' => $this->isAdmin(),
            'role' => $this->isAdmin() ? 'ROLE_ADMIN' : null,
        ]);
    }
}
