<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class HomeController extends AbstractController
{
    #[Route('/', name: 'app_home')]
    public function index(): Response
    {
        return $this->servePublicPage('/public/index.html');
    }

    #[Route('/admin.html', name: 'app_admin')]
    public function admin(): Response
    {
        // AdminGuardListener protège /admin.html ; contenu servi depuis templates/.
        return $this->servePublicPage('/templates/admin.html');
    }

    private function servePublicPage(string $relativePath): Response
    {
        $path = $this->getParameter('kernel.project_dir') . $relativePath;

        if (!is_file($path)) {
            return new Response('Interface introuvable.', Response::HTTP_NOT_FOUND);
        }

        $content = file_get_contents($path);

        return new Response($content !== false ? $content : '', Response::HTTP_OK, [
            'Content-Type' => 'text/html; charset=UTF-8',
        ]);
    }
}
