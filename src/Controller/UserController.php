<?php

namespace App\Controller;

use App\Security\GuestManager;
use App\Security\UserAuth;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Authentification utilisateur DocBrain (séparée de l'admin /admin).
 *
 *   GET  /login      : formulaire de connexion
 *   POST /login      : vérifie identifiants, ouvre la session, -> /
 *   GET  /register   : formulaire d'inscription
 *   POST /register   : crée le compte, ouvre la session, -> /
 *   GET  /logout     : ferme la session utilisateur, -> /login
 *
 * (Pas de Twig dans ce projet : templates HTML bruts.)
 */
class UserController extends AbstractController
{
    public function __construct(private readonly UserAuth $userAuth, private readonly GuestManager $guestManager)
    {
    }

    #[Route('/login', name: 'app_login', methods: ['GET'])]
    public function loginPage(): Response
    {
        if ($this->userAuth->isAuthenticated()) {
            return new RedirectResponse('/');
        }

        return $this->html('templates/user_login.html');
    }

    #[Route('/login', name: 'app_login_post', methods: ['POST'])]
    public function login(Request $request): Response
    {
        $username = (string) $request->request->get('username', $request->request->get('user', ''));
        $password = (string) $request->request->get('password', '');

        if ($this->userAuth->login($username, $password)) {
            // historique non connecté n'est PAS en base ; import optionnel via POST /api/chats/import
            return new RedirectResponse('/');
        }

        return new RedirectResponse('/login?error=1');
    }

    #[Route('/register', name: 'app_register', methods: ['GET'])]
    public function registerPage(): Response
    {
        if ($this->userAuth->isAuthenticated()) {
            return new RedirectResponse('/');
        }

        return $this->html('templates/register.html');
    }

    #[Route('/register', name: 'app_register_post', methods: ['POST'])]
    public function register(Request $request): Response
    {
        $username = (string) $request->request->get('username', '');
        $password = (string) $request->request->get('password', '');
        $email = $request->request->get('email');
        $email = is_string($email) ? $email : null;

        $confirm = $request->request->get('password_confirm');
        if (!is_string($confirm) || $confirm !== $password) {
            return new RedirectResponse('/register?error=confirm');
        }

        $id = $this->userAuth->register($username, $password, $email);
        if ($id === null) {
            return new RedirectResponse('/register?error=1');
        }

        $this->userAuth->login($username, $password);
        // import d'une conversation en cours via POST /api/chats/import (front-end)

        return new RedirectResponse('/');
    }

    /** Utilisateur connecté (pour la barre latérale). */
    #[Route('/api/me', name: 'app_api_me', methods: ['GET'])]
    public function me(): \Symfony\Component\HttpFoundation\JsonResponse
    {
        $user = $this->userAuth->currentUser();

        return new \Symfony\Component\HttpFoundation\JsonResponse([
            'success' => true,
            'authenticated' => $user !== null,
            'user' => $user,
        ]);
    }

    #[Route('/logout', name: 'app_logout', methods: ['GET', 'POST'])]
    public function logout(): Response
    {
        $this->userAuth->logout();

        // déconnexion : repasse en mode invité sur `/`, sans blocage
        return new RedirectResponse('/');
    }

    private function html(string $projectRelativePath): Response
    {
        $path = $this->getParameter('kernel.project_dir') . '/' . $projectRelativePath;
        $content = is_file($path) ? file_get_contents($path) : '';

        return new Response($content !== false ? $content : '', 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
