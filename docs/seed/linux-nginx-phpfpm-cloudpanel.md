# Linux / Nginx / PHP-FPM / CloudPanel

Fiche technique **Linux / Nginx / PHP-FPM / CloudPanel** : **timeouts**, **reverse proxy**,
**permissions**, **SSL**, virtual hosts, PHP-FPM pools, et déploiement sécurisé. DocBrain tourne
sur CloudPanel (Nginx + PHP-FPM). PHP exige `max_execution_time = 300` pour les appels Ollama
longs, Nginx `fastcgi_read_timeout = 300s`, PHP-FPM `request_terminate_timeout = 300`, et
`proxy_read_timeout` sur le reverse proxy.

## Nginx : virtual host complet

```nginx
server {
    listen 443 ssl http2;
    server_name docbrain.example.com;
    root /home/site/htdocs/docbrain/public;     # webroot = dossier public/ Symfony
    index index.php;

    # --- SSL ---
    ssl_certificate     /etc/letsencrypt/live/docbrain.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/docbrain.example.com/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_prefer_server_ciphers off;

    # --- Timeouts Nginx (requêtes longues : génération Ollama) ---
    client_max_body_size 32M;
    proxy_connect_timeout 10s;
    proxy_send_timeout    300s;
    proxy_read_timeout    300s;     # éviter 504 pendant la génération
    send_timeout          300s;
    keepalive_timeout     75s;

    # En-têtes sécurité
    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options SAMEORIGIN always;
    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;

    location / {
        try_files $uri /index.php$is_args$args;    # front controller Symfony
    }

    # FastCGI → PHP-FPM
    location ~ ^/index\.php(/|$) {
        fastcgi_pass unix:/run/php/php8.4-fpm-docbrain.sock;   # ou 127.0.0.1:9000
        fastcgi_split_path_info ^(.+\.php)(/.*)$;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        fastcgi_param HTTP_PROXY "";               # protection httpoxy

        # --- Timeouts FastCGI ---
        fastcgi_connect_timeout 10s;
        fastcgi_send_timeout    300s;
        fastcgi_read_timeout    300s;              # laisser PHP/Ollama finir (éviter 504)
        fastcgi_buffers 16 16k;
        fastcgi_buffer_size 32k;
        internal;
    }

    location ~ \.php$ { return 404; }
    location ~ /\.(?!well-known).* { deny all; }   # fichiers cachés
}

# Redirection HTTP → HTTPS
server {
    listen 80;
    server_name docbrain.example.com;
    return 301 https://$host$request_uri;
}
```

## Reverse proxy Nginx (devant l'application)

```nginx
server {
    listen 443 ssl http2;
    server_name app.example.com;

    location / {
        proxy_pass http://127.0.0.1:8080;          # backend (PHP-FPM front controller, Ollama, etc.)
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header X-Forwarded-Host $host;

        # --- Timeouts reverse proxy ---
        proxy_connect_timeout 10s;
        proxy_send_timeout    300s;
        proxy_read_timeout    300s;                # ne pas couper la génération LLM
        proxy_buffering off;                       # utile pour le streaming SSE
    }
}
```

Application derrière proxy : faire confiance aux en-têtes forwarded (Symfony `framework.trusted_proxies`).

## PHP-FPM : pool et timeouts

```ini
; /etc/php/8.4/fpm/pool.d/docbrain.conf
[docbrain]
user = docbrain
group = docbrain
listen = /run/php/php8.4-fpm-docbrain.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660

pm = dynamic
pm.max_children = 20
pm.start_servers = 4
pm.min_spare_servers = 2
pm.max_spare_servers = 8
pm.max_requests = 500

; --- Timeouts PHP-FPM ---
request_terminate_timeout = 300        ; tuer le worker après 300 s (0 = jamais)
request_slowlog_timeout = 30s
slowlog = /var/log/php8.4-fpm-docbrain.slowlog
```

```ini
; php.ini / .user.ini (DocBrain : public/.user.ini)
max_execution_time = 300
max_input_time     = 300
memory_limit       = 256M
expose_php         = Off
display_errors     = Off
log_errors         = On
upload_max_filesize = 32M
post_max_size      = 32M
; opcache recommandé en production
opcache.enable = 1
opcache.validate_timestamps = 0
```

DocBrain applique aussi en `public/index.php` : `set_time_limit(300)`, `max_execution_time=300`,
`max_input_time=300`. L'état `stream=false` + `num_predict=450` + `top_k=3` vers Ollama borne la
durée de génération ; `CURLOPT_TIMEOUT=300` côté cURL.

## Linux : permissions

Principe du moindre privilège. L'utilisateur du pool PHP-FPM possède les fichiers ; Nginx
(`www-data`) lit le webroot ; `var/cache` et `var/log` sont inscriptibles par PHP-FPM.

```bash
# Propriétaire = utilisateur PHP-FPM ; groupe = www-data (lecture Nginx)
sudo chown -R docbrain:www-data /home/site/htdocs/docbrain

# Dossiers 755, fichiers 644
sudo find /home/site/htdocs/docbrain -type d -exec chmod 755 {} \;
sudo find /home/site/htdocs/docbrain -type f -exec chmod 644 {} \;

# Écriture PHP-FPM : cache, logs, uploads, sessions
sudo chmod -R 775 /home/site/htdocs/docbrain/var
sudo chmod -R 775 /home/site/htdocs/docbrain/public/uploads 2>/dev/null || true

# Secrets : non lisibles par le web, hors webroot
sudo chmod 600 /home/site/htdocs/docbrain/.env
# Ne jamais exposer .git, .env, var, vendor hors public/
```

- webroot = `public/` uniquement. `var/`, `.env`, `vendor/`, `src/` hors de portée HTTP.
- Ne pas faire tourner PHP-FPM en `root`. `php-fpm` recharge : `sudo systemctl reload php8.4-fpm`.
- Nginx test : `sudo nginx -t` puis `sudo systemctl reload nginx`.

## SSL / HTTPS

```bash
# Let's Encrypt (certbot)
sudo certbot --nginx -d docbrain.example.com -d www.docbrain.example.com
sudo certbot renew --dry-run
```

- `Strict-Transport-Security`, `ssl_protocols TLSv1.2 TLSv1.3`, `http2`, redirection 301 HTTP→HTTPS.
- Certificats CloudPanel : interface CloudPanel → SSL, ou Let's Encrypt auto. Vérifier `fullchain.pem` + `privkey.pem`.
- HSTS, `Secure`+`HttpOnly`+`SameSite` sur les cookies (session admin DocBrain `/admin`).

## CloudPanel

CloudPanel est un panneau d'hébergement Nginx + PHP-FPM. Site DocBrain : webroot `/home/<user>/htdocs/<site>/public`,
vhost Nginx géré par CloudPanel, pool PHP-FPM par site, certificat SSL Let's Encrypt intégré.

Checklist CloudPanel :

1. **Site** : type PHP, domaine `docbrain.gabriel-cassano.be`, webroot `.../public`.
2. **PHP version** 8.4, extensions `pdo_pgsql`, `pgsql`, `mbstring`, `curl`, `json`, `opcache`.
3. **Vhost Nginx** (onglet vhost) : `fastcgi_read_timeout 300s`, `proxy_read_timeout 300s`, `client_max_body_size`.
4. **`.user.ini`** dans `public/` : `max_execution_time=300`, `max_input_time=300` (déjà présent).
5. **PHP-FPM** : `request_terminate_timeout=300`.
6. **`.env`** (hors webroot ou protégé) : `DATABASE_URL`, `OLLAMA_HOST`, `ADMIN_USER`, `ADMIN_PASSWORD`, `APP_SECRET`.
7. **SSL** : Let's Encrypt, renouvellement auto, forcer HTTPS.
8. **Permissions** : `chown` utilisateur site + `chmod` 755/644 + `var/` inscriptible.
9. **Reload** : `systemctl reload nginx`, `systemctl reload php8.4-fpm`.
10. **Cache Symfony** : `php bin/console cache:clear`, `cache:warmup`, `composer dump-autoload -o`.

## CLI utile

```bash
sudo nginx -t && sudo systemctl reload nginx
sudo systemctl reload php8.4-fpm
sudo systemctl status php8.4-fpm nginx
tail -f /var/log/nginx/error.log
php -m | grep -E 'pdo_pgsql|pgsql|curl|mbstring'
```
