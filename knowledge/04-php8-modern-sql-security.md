# PHP 8 moderne & bonnes pratiques SQL / sécurité

Fiche technique **PHP 8 moderne** (8.1 → 8.4) et **bonnes pratiques SQL & sécurité** : typage
strict, **requêtes préparées PDO**, Oracle **`oci_parse`**, enums, readonly, propriétés typées,
match, fibers, nullsafe, union/intersection types, attributs, et protections anti-injection.

## PHP 8 : nouveautés et typage strict

```php
<?php
declare(strict_types=1);   // typage strict : pas de coercition implicite des scalaires

// Propriétés typées + readonly (PHP 8.1) : immuable après initialisation
final class Money
{
    public function __construct(
        public readonly int $amountCents,      // promotion de propriétés + readonly
        public readonly string $currency = 'EUR',
    ) {}

    // readonly class (PHP 8.2) : toutes les propriétés readonly
}

readonly class Point
{
    public function __construct(public float $x, public float $y) {}
}

// Enums (PHP 8.1)
enum Status: string                 // enum adossée (backed enum)
{
    case Draft   = 'draft';
    case Published = 'published';
    case Archived  = 'archived';

    public function label(): string
    {
        return match ($this) {      // match (PHP 8.0) : expression exhaustive, sans fallthrough
            self::Draft     => 'Brouillon',
            self::Published => 'Publié',
            self::Archived  => 'Archivé',
        };
    }
}

// Union types + nullsafe + ??=
function parse(string|int|null $value): int|string
{
    return $value ?? throw new \InvalidArgumentException('valeur requise');  // throw expression (8.0)
}

$name = $user?->profile?->name ?? 'anonyme';   // nullsafe operator (8.0)
$config['key'] ??= 'default';                   // ??= (8.0)

// Intersection types (8.1) & DNF types (8.2)
function handle(Countable&Iterator $c): void {}

// Fibers (8.1) : coroutines coopératives
$fiber = new Fiber(function (): void {
    $value = Fiber::suspend('pause');
    // reprend avec $fiber->resume($x)
});
$fiber->start();
$fiber->resume('go');

// First-class callable syntax (8.1)
$fn = strlen(...);          // Closure à partir d'un appelable
array_map(strtoupper(...), ['a', 'b']);

// Clonage readonly ajusté (8.3), constantes typées de classe (8.3), attributs sur constantes…
```

### Bonnes pratiques typage

- `declare(strict_types=1);` en haut de chaque fichier.
- `int`, `string`, `float`, `bool`, `array`, `?T`, unions, `never`, `void`, `mixed`.
- Propriétés typées + `readonly` ; constructeurs promus ; `final` par défaut.
- `enum` au lieu de constantes magiques ; `match` au lieu de `switch`.
- Ne jamais faire confiance à l'entrée : valider/filtrer (`filter_var`, `FILTER_VALIDATE_*`).

## Bonnes pratiques SQL : requêtes préparées

**Jamais** concaténer des données utilisateur dans le SQL. Toujours des **requêtes préparées**
(paramètres liés). Cela prévient les injections SQL.

### PDO (MySQL / PostgreSQL / SQLite) — exemple complet sécurisé

```php
<?php
declare(strict_types=1);

$pdo = new PDO(
    'pgsql:host=127.0.0.1;port=5432;dbname=app',
    'app_user',
    'secret',
    [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,   // exceptions, pas de silence
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,                     // préparées NATIVES côté SGBD
        PDO::ATTR_STRINGIFY_FETCHES  => false,
    ]
);

// Requête préparée nommée + binding typé
$sql = 'SELECT id, email FROM users WHERE email = :email AND active = :active LIMIT :limit';
$stmt = $pdo->prepare($sql);
$stmt->bindValue(':email', $email, PDO::PARAM_STR);
$stmt->bindValue(':active', true, PDO::PARAM_BOOL);
$stmt->bindValue(':limit', 25, PDO::PARAM_INT);
$stmt->execute();
$rows = $stmt->fetchAll();

// INSERT préparé
$ins = $pdo->prepare('INSERT INTO users (email, password_hash) VALUES (:email, :hash)');
$ins->execute([
    ':email' => $email,
    ':hash'  => password_hash($plainPassword, PASSWORD_DEFAULT),   // bcrypt/argon2id
]);

// Transaction
try {
    $pdo->beginTransaction();
    // … opérations …
    $pdo->commit();
} catch (\Throwable $e) {
    $pdo->rollBack();
    throw $e;
}
```

### Oracle — `oci_parse` + `oci_bind_by_name` (exemple complet)

```php
<?php
declare(strict_types=1);

// Connexion Oracle (oci8). Le SQL contient des placeholders NOMMÉS ':name', jamais des valeurs.
$conn = oci_connect('app_user', 'secret', '//db-host:1521/ORCLPDB1', 'AL32UTF8');
if ($conn === false) {
    $e = oci_error();
    throw new \RuntimeException('Connexion Oracle échouée: ' . ($e['message'] ?? 'inconnue'));
}

$sql = 'SELECT id, email FROM users WHERE email = :email AND status = :status FETCH FIRST :n ROWS ONLY';
// NB : FETCH FIRST :n ROWS ONLY — selon version Oracle, binder une ligne numérique.
$stmt = oci_parse($conn, $sql);          // préparer la requête
if ($stmt === false) {
    $e = oci_error($conn);
    throw new \RuntimeException('oci_parse a échoué: ' . ($e['message'] ?? ''));
}

// Lier les valeurs (jamais concaténées dans le SQL)
oci_bind_by_name($stmt, ':email', $email, -1, SQLT_CHR);
oci_bind_by_name($stmt, ':status', $status, -1, SQLT_CHR);
$n = 25;
oci_bind_by_name($stmt, ':n', $n, -1, SQLT_INT);

$ok = oci_execute($stmt, OCI_COMMIT_ON_SUCCESS);   // exécuter
if ($ok === false) {
    $e = oci_error($stmt);
    throw new \RuntimeException('oci_execute a échoué: ' . ($e['message'] ?? ''));
}

$rows = [];
while (($row = oci_fetch_array($stmt, OCI_ASSOC + OCI_RETURN_NULLS)) !== false) {
    $rows[] = $row;
}

oci_free_statement($stmt);

// INSERT Oracle préparé
$ins = oci_parse($conn, 'INSERT INTO users (email, password_hash) VALUES (:email, :hash)');
oci_bind_by_name($ins, ':email', $email);
oci_bind_by_name($ins, ':hash', $hash);
oci_execute($ins, OCI_COMMIT_ON_SUCCESS);
oci_free_statement($ins);

oci_close($conn);
```

### Pourquoi les requêtes préparées protègent

Le SGBD sépare la **structure** SQL (préparée une fois) des **données** (paramètres liés).
Une entrée comme `' OR '1'='1` ou `'; DROP TABLE users; --` reste une **valeur littérale**, jamais
du code SQL. Ne pas échapper manuellement : lier les paramètres. Les identifiants (noms de tables/
colonnes) ne sont **pas** liés : les valider contre une liste blanche.

## Sécurité web & PHP

- **Mots de passe** : `password_hash($pwd, PASSWORD_DEFAULT)`, vérifier `password_verify()`. Jamais MD5/SHA1 ni en clair.
- **Sessions** : `session_regenerate_id(true)` au login ; cookies `HttpOnly`, `Secure`, `SameSite=Lax/Strict`.
- **CSRF** : token par formulaire/session, vérifier en `hash_equals`. (Symfony : CSRF intégré.)
- **XSS** : échapper la sortie. HTML → `htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`. Twig auto-échappe.
- **En-têtes** : `Content-Security-Policy`, `X-Content-Type-Options: nosniff`, `X-Frame-Options`, `Strict-Transport-Security`.
- **Comparaisons secrets** : `hash_equals($known, $userInput)` (temps constant).
- **Secrets** : jamais dans le dépôt ; variables d'environnement ; `ADMIN_PASSWORD_HASH` plutôt que mot de passe en clair.
- **Auth admin DocBrain** : `/admin`, `admin` / `DocBrain#2026!Admin`, session `HttpOnly`, `hash_equals`.
- **Erreurs** : ne pas exposer `display_errors` en production ; logger ; messages génériques côté client.
- **Fichiers uploadés** : valider type/taille, nom aléatoire, stocker hors webroot, `chmod` restrictif.
- **SQL** : requêtes préparées (`PDO::ATTR_EMULATE_PREPARES=false`, `oci_parse`+`oci_bind_by_name`), liste blanche pour identifiants, transactions.
