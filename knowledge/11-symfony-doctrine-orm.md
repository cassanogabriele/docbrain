# Symfony & Doctrine ORM : Repository, QueryBuilder et sécurité SQL

Fiche technique **Symfony & Doctrine ORM** (Symfony 7.4, Doctrine ORM 3, PHP 8.2+) : accès aux données
via **Repository**, construction de requêtes avec **QueryBuilder**, prévention des **injections SQL**,
et bonnes pratiques de sécurité. Exemples complets et directement réutilisables.

## Repository personnalisé : point d'entrée de l'accès aux données

Un **Repository** centralise les requêtes d'une entité. Dans Symfony, on étend `ServiceEntityRepository`
et on le déclare dans l'entité via `#[ORM\Entity(repositoryClass: ...)]`. Le repository est injecté dans
les services et contrôleurs ; il ne faut jamais écrire de SQL dans un contrôleur.

```php
<?php

namespace App\Repository;

use App\Entity\Product;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Product>
 */
class ProductRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Product::class);
    }
}
```

```php
#[ORM\Entity(repositoryClass: ProductRepository::class)]
#[ORM\Table(name: 'products')]
class Product
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $name = '';

    #[ORM\Column(type: 'decimal', precision: 10, scale: 2)]
    private string $price = '0.00';
}
```

## Comment faire une requête sécurisée avec QueryBuilder dans Symfony ?

Une requête **sécurisée** avec le `QueryBuilder` de Doctrine repose sur trois règles :
**jamais de concaténation de valeur utilisateur dans le DQL/SQL**, **paramètres liés** (`setParameter`),
et **validation stricte** des entrées (types, bornes, tri autorisé). Le QueryBuilder échappe les
paramètres liés : le driver les envoie séparément de la requête (requête préparée côté base).

```php
<?php

namespace App\Repository;

use App\Entity\Product;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Product>
 */
class ProductRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Product::class);
    }

    /**
     * Recherche filtrée et paginée, 100 % paramétrée.
     *
     * @return Product[]
     */
    public function searchSecure(string $term, ?float $maxPrice = null, int $limit = 20): array
    {
        $limit = max(1, min(100, $limit)); // borne défensive

        $qb = $this->createQueryBuilder('p')
            ->where('p.name LIKE :term')
            ->setParameter('term', '%' . trim($term) . '%')
            ->orderBy('p.name', 'ASC')
            ->setMaxResults($limit);

        if ($maxPrice !== null) {
            $qb->andWhere('p.price <= :maxPrice')
               ->setParameter('maxPrice', $maxPrice);
        }

        return $qb->getQuery()->getResult();
    }
}
```

## Sécurité SQL : ce qu'il ne faut jamais faire

La faille classique est la **concaténation** d'une valeur utilisateur dans le DQL ou le SQL. Ici la
variable `$term` provient de la requête HTTP et se retrouve collée directement dans la requête : un
attaquant peut injecter du DQL et modifier la logique, voire exfiltrer des données.

```php
// ❌ DANGEREUX : injection DQL/SQL possible
public function searchUnsafe(string $term): array
{
    return $this->createQueryBuilder('p')
        ->where("p.name LIKE '%" . $term . "%'") // JAMAIS
        ->getQuery()
        ->getResult();
}
```

```php
// ✅ SÛR : la valeur reste un paramètre lié, jamais interprétée comme du DQL
public function searchSafe(string $term): array
{
    return $this->createQueryBuilder('p')
        ->where('p.name LIKE :term')
        ->setParameter('term', '%' . $term . '%')
        ->getQuery()
        ->getResult();
}
```

## Paramètres liés : QueryBuilder (DQL) et SQL natif

Avec `setParameter()`, Doctrine génère un placeholder `:name` et transmet la valeur séparément au
driver PDO. Avec `setParameter('ids', $ids, ArrayParameterType::INTEGER)` on lie un tableau pour un
`IN (...)`. Pour du SQL natif, on passe par `Connection::executeQuery()` avec des paramètres, jamais
par une chaîne concaténée. Le `QueryBuilder` ne protège **que** les valeurs liées : noms de colonnes,
tables, ordre `ORDER BY` et direction ne doivent **jamais** être liés ni venir directement de l'utilisateur.

```php
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final class ProductQueryService
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /** @param int[] $ids */
    public function findByIds(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }

        return $this->connection->executeQuery(
            'SELECT id, name, price FROM products WHERE id IN (:ids)',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER]
        )->fetchAllAssociative();
    }
}
```

## Tri et colonnes dynamiques : liste blanche obligatoire

On ne lie pas un nom de colonne. La méthode sûre consiste à mapper une valeur publique à une colonne
réelle via une **liste blanche**. Toute clé absente de la liste retombe sur un tri par défaut.

```php
<?php

namespace App\Repository;

use App\Entity\Product;
use Doctrine\ORM\QueryBuilder;

final class SortableProductQuery
{
    private const ALLOWED_SORTS = [
        'name'  => 'p.name',
        'price' => 'p.price',
        'id'    => 'p.id',
    ];

    public function build(QueryBuilder $qb, string $sort, string $direction): QueryBuilder
    {
        $column = self::ALLOWED_SORTS[$sort] ?? self::ALLOWED_SORTS['name'];
        $dir = strtoupper($direction) === 'DESC' ? 'DESC' : 'ASC';

        return $qb->orderBy($column, $dir);
    }
}
```

## Injecter les paramètres utilisateur : validation et DTO

Le QueryBuilder protège les valeurs, pas la sémantique métier. Validez les entrées avec le
**Validator** Symfony ou un `#[MapQueryString]` typé, et convertissez-les en types attendus
(`int`, `float`, `bool`, `DateTimeImmutable`) avant de les lier. Une entrée validée réduit les
risques d'erreurs 500, de pagination abusive et de requêtes coûteuses (DoS applicatif).

```php
<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final class ProductSearchCriteria
{
    #[Assert\Length(max: 100)]
    public string $term = '';

    #[Assert\PositiveOrZero]
    public ?float $maxPrice = null;

    #[Assert\Range(min: 1, max: 100)]
    public int $limit = 20;

    #[Assert\Choice(choices: ['name', 'price', 'id'])]
    public string $sort = 'name';

    #[Assert\Choice(choices: ['asc', 'desc'])]
    public string $direction = 'asc';
}
```

## Transactions et intégrité des données

Pour plusieurs écritures liées, encadrez-les dans une **transaction** et laissez Doctrine gérer le
flush/rollback. En cas d'exception, `EntityManager` peut être fermé : on ne le réutilise pas tel quel,
on le réinitialise (`ManagerRegistry::resetManager()`) ou on laisse le kernel recréer la requête.

```php
<?php

namespace App\Service;

use App\Entity\Order;
use App\Entity\OrderLine;
use Doctrine\ORM\EntityManagerInterface;

final class OrderService
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function create(array $lines): Order
    {
        $order = new Order();

        $this->em->wrapInTransaction(function () use ($order, $lines): void {
            foreach ($lines as $line) {
                $order->addLine(new OrderLine($line['productId'], $line['quantity']));
            }
            $this->em->persist($order);
        });

        return $order;
    }
}
```

## Bonnes pratiques de sécurité Doctrine/Symfony

- **Toujours** `setParameter()` pour les valeurs ; ne jamais concaténer une entrée utilisateur.
- **Jamais** de nom de table/colonne/ordre lié depuis l'utilisateur : utiliser une liste blanche.
- Valider et typer les entrées (`#[MapQueryString]`, Validator, `filter_var`).
- Borner `setMaxResults()` et la profondeur de pagination pour éviter les requêtes abusives.
- Utiliser `ArrayParameterType::INTEGER` pour les `IN (...)` avec des identifiants numériques.
- Éviter le SQL natif ; s'il est nécessaire, passer par `Connection` avec paramètres liés.
- Ne jamais exposer les messages d'erreur SQL bruts en production (fuite de schéma).
- Activer les logs de requêtes lentes et les index adaptés (`EXPLAIN ANALYZE`).
- Mettre à jour Doctrine/Symfony : les correctifs de sécurité sont fréquents.
