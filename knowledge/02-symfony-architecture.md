# Architecture Symfony

Fiche technique **Architecture Symfony** (Symfony 7.4, PHP 8.2+) : noyau, conteneur de services,
**injection de dépendances**, **contrôleurs**, **Doctrine ORM**, **sécurité**, routing, et exemples
de code complets.

## Architecture Symfony : structure d'un projet

```
mon-app/
├── bin/console                # CLI Symfony
├── config/
│   ├── bundles.php            # bundles activés
│   ├── services.yaml          # déclaration + injection de dépendances
│   ├── routes.yaml            # routing
│   └── packages/              # configuration par bundle (doctrine, framework, security…)
├── migrations/                # migrations Doctrine
├── public/index.php           # point d'entrée HTTP (front controller)
├── src/
│   ├── Controller/            # contrôleurs (routes + réponses)
│   ├── Entity/                # entités Doctrine
│   ├── Repository/            # repositories Doctrine
│   ├── Service/               # services métier
│   ├── Security/              # authentification / voters
│   └── Kernel.php             # noyau Symfony
├── templates/                 # templates Twig
└── var/cache/ + var/log/      # cache & logs
```

## Services et injection de dépendances (DI)

Symfony autowire les services : le conteneur injecte automatiquement les dépendances typées.
Par défaut, `App\` dans `config/services.yaml` enregistre chaque classe comme service.

```yaml
# config/services.yaml
services:
    _defaults:
        autowire: true      # injection automatique par type
        autoconfigure: true # enregistrement automatique (commandes, listeners…)
        public: false

    App\:
        resource: '../src/'
        exclude:
            - '../src/Entity/'
            - '../src/Kernel.php'

    # Service nommé explicitement avec arguments
    App\Service\ReportGenerator:
        arguments:
            $format: '%env(REPORT_FORMAT)%'
            $maxRows: 500
```

### Exemple complet : service métier avec injection de dépendances

```php
<?php
declare(strict_types=1);

namespace App\Service;

use Psr\Log\LoggerInterface;

final class InvoiceService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
        private readonly string $currency = 'EUR',
    ) {
    }

    public function createInvoice(int $customerId, float $amount): Invoice
    {
        $invoice = new Invoice();
        $invoice->setCustomerId($customerId);
        $invoice->setAmount($amount);
        $invoice->setCurrency($this->currency);

        $this->em->persist($invoice);
        $this->em->flush();
        $this->logger->info('Facture créée', ['id' => $invoice->getId()]);

        return $invoice;
    }
}
```

On injecte ensuite `InvoiceService` par **autowiring** dans un contrôleur ou un autre service, ou
on récupère le service via `Symfony\Component\DependencyInjection\Attribute\Autowire`. Privilégier
l'injection par constructeur et `readonly`.

## Contrôleurs

Un contrôleur est une classe légère qui retourne une `Response`. `AbstractController` donne accès
à `$this->json()`, `$this->render()`, `$this->redirectToRoute()`, `$this->createNotFoundException()`.

### Exemple complet : contrôleur API JSON

```php
<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\InvoiceService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/invoices', name: 'api_invoice_')]
final class InvoiceController extends AbstractController
{
    public function __construct(private readonly InvoiceService $invoices)
    {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return $this->json(['success' => true, 'data' => []]);
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data) || !isset($data['customerId'], $data['amount'])) {
            return $this->json(['success' => false, 'error' => 'customerId et amount requis.'], 400);
        }

        $invoice = $this->invoices->createInvoice((int) $data['customerId'], (float) $data['amount']);

        return $this->json(['success' => true, 'id' => $invoice->getId()], Response::HTTP_CREATED);
    }
}
```

## Doctrine ORM

Doctrine mappe les entités PHP sur des tables. `EntityManagerInterface` persiste/flushe ;
les repositories requêtent. Attributs `#[ORM\Entity]`, `#[ORM\Column]`, `#[ORM\Id]`.

### Exemple complet : entité

```php
<?php
declare(strict_types=1);

namespace App\Entity;

use App\Repository\InvoiceRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: InvoiceRepository::class)]
#[ORM\Table(name: 'invoices')]
class Invoice
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private int $customerId = 0;

    #[ORM\Column(type: 'integer')]   // stocké en centimes : éviter le float pour l'argent
    private int $amountCents = 0;

    #[ORM\Column(length: 3)]
    private string $currency = 'EUR';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getCustomerId(): int { return $this->customerId; }
    public function setCustomerId(int $v): static { $this->customerId = $v; return $this; }
    public function getAmountCents(): int { return $this->amountCents; }
    public function setAmount(float $amount): static { $this->amountCents = (int) round($amount * 100); return $this; }
    public function getCurrency(): string { return $this->currency; }
    public function setCurrency(string $v): static { $this->currency = $v; return $this; }
}
```

### Exemple complet : repository

```php
<?php
declare(strict_types=1);

namespace App\Repository;

use App\Entity\Invoice;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

final class InvoiceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Invoice::class);
    }

    /** @return list<Invoice> */
    public function findByCustomer(int $customerId, int $limit = 50): array
    {
        return $this->createQueryBuilder('i')
            ->andWhere('i.customerId = :customerId')
            ->setParameter('customerId', $customerId)
            ->orderBy('i.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
```

```php
// Transactions
$em->wrapInTransaction(function ($em): void {
    $em->persist($invoice);
    $em->flush();
});
```

### Migrations

```bash
php bin/console make:migration
php bin/console doctrine:migrations:migrate
```

## Sécurité

Symfony Security gère l'authentification, l'autorisation, les voters, CSRF et le hachage des mots
de passe. `#[IsGranted]`, `denyAccessUnlessGranted()`, firewalls, providers.

### Exemple complet : utilisateur + hachage du mot de passe

```php
<?php
declare(strict_types=1);

namespace App\Entity;

use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    private ?int $id = null;
    private string $email = '';
    private string $password = '';        // mot de passe HASHÉ, jamais en clair
    /** @var list<string> */
    private array $roles = ['ROLE_USER'];

    public function getUserIdentifier(): string { return $this->email; }
    public function getRoles(): array { return $this->roles; }
    public function getPassword(): ?string { return $this->password; }
    public function setPassword(string $hashed): void { $this->password = $hashed; }
    public function eraseCredentials(): void {}   // Symfony 7 : no-op
}
```

```php
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

public function register(string $email, string $plainPassword, UserPasswordHasherInterface $hasher): User
{
    $user = new User();
    $user->setEmail($email);
    $user->setPassword($hasher->hashPassword($user, $plainPassword));  // bcrypt/argon2id
    // ne JAMAIS stocker $plainPassword
    return $user;
}
```

### Protéger un contrôleur

```php
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin', name: 'admin_')]
#[IsGranted('ROLE_ADMIN')]
final class AdminController extends AbstractController
{
    #[Route('/dashboard', name: 'dashboard')]
    public function dashboard(): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');   // garde explicite
        return $this->render('admin/dashboard.html.twig');
    }
}
```

```yaml
# config/packages/security.yaml
security:
    password_hashers:
        Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface: 'auto'
    providers:
        app_users:
            entity: { class: App\Entity\User, property: email }
    firewalls:
        main:
            lazy: true
            provider: app_users
            form_login: { login_path: login, check_path: login }
            logout: { path: logout }
    access_control:
        - { path: ^/admin, roles: ROLE_ADMIN }
```

## Routing

```php
#[Route('/users/{id}', name: 'user_show', methods: ['GET'], requirements: ['id' => '\d+'])]
public function show(int $id): Response { /* … */ }
```

```yaml
# config/routes.yaml
user_show:
    path: /users/{id}
    controller: App\Controller\UserController::show
    requirements: { id: '\d+' }
```

## CLI utile

```bash
php bin/console debug:router
php bin/console debug:container
php bin/console cache:clear
php bin/console lint:container
```
