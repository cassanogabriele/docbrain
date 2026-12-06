#!/usr/bin/env php
<?php
/**
 * DocBrain — script CLI d'apprentissage / ingestion de masse.
 *
 * Wrapper autonome : démarre le noyau Symfony et exécute la commande
 * `app:train-docbrain` (App\Command\TrainDocbrainCommand), qui réutilise
 * EXACTEMENT le pipeline `/admin` (App\Service\DocumentIngestionService).
 *
 * Usage :
 *   php scripts/train_docbrain.php                 # ingère ./knowledge
 *   php scripts/train_docbrain.php knowledge       # répertoire explicite
 *   php scripts/train_docbrain.php knowledge --force
 *   php scripts/train_docbrain.php knowledge --dry-run
 *   php scripts/train_docbrain.php knowledge --extensions=md,txt,php,sql
 *
 * Idempotent : hash SHA-256 du contenu, fichier inchangé sauté, fichier
 * modifié ré-ingéré proprement, aucun doublon.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Ce script doit être exécuté en ligne de commande.\n");
    exit(1);
}

$projectRoot = dirname(__DIR__);
$autoload = $projectRoot . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "vendor/autoload.php introuvable. Lancez `composer install`.\n");
    exit(1);
}

require $autoload;

// Charger .env si Symfony Runtime ne l'a pas déjà fait.
if (is_file($projectRoot . '/.env')) {
    (new \Symfony\Component\Dotenv\Dotenv())->bootEnv($projectRoot . '/.env');
}

use App\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

$env = $_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? 'dev';
$debug = (bool) ($_SERVER['APP_DEBUG'] ?? $_ENV['APP_DEBUG'] ?? ($env !== 'prod'));

$kernel = new Kernel($env, $debug);
$kernel->boot();

$application = new Application($kernel);
$application->setAutoExit(false);
$application->setCatchExceptions(false);

// Réécrire argv : appeler la commande `app:train-docbrain`.
$argv = $_SERVER['argv'] ?? [];
$script = array_shift($argv);                 // retirer le nom du script
$argv = array_merge(['docbrain-train', 'app:train-docbrain'], $argv);
$_SERVER['argv'] = $argv;

$exitCode = $application->run(new \Symfony\Component\Console\Input\ArgvInput($argv), new \Symfony\Component\Console\Output\ConsoleOutput());

exit($exitCode);
