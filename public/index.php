<?php

use App\Kernel;

// Requêtes longues (génération Ollama) : autoriser jusqu'à 300 s d'exécution PHP.
// (NB : le timeout serveur Nginx fastcgi_read_timeout + PHP-FPM request_terminate_timeout
//  doivent aussi être à 300s — voir note CloudPanel.)
if (function_exists('set_time_limit')) { @set_time_limit(300); }
if (function_exists('ini_set')) {
    @ini_set('max_execution_time', '300');
    @ini_set('max_input_time', '300');
}

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context) {
    return new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
};
