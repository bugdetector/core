root /var/www/app/public_html;
index index.php;

server_tokens off;
# Keep in sync with post_max_size in docker/php/app.ini.
client_max_body_size 40M;

# Re-resolve the php container on restart instead of caching its first IP.
resolver 127.0.0.11 valid=10s;
set $php_upstream php:9000;

# Hidden files such as .htaccess.
location ~ /\. {
    deny all;
}

# Uploaded files are served through the application (access control).
location ^~ /files {
    rewrite ^ /index.php last;
}

location / {
    try_files $uri /index.php$is_args$args;
}

# Only the front controller is executed; any other .php URL goes through it.
location ~ \.php$ {
    rewrite ^ /index.php last;
}

location = /index.php {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/index.php;
    fastcgi_param HTTP_AUTHORIZATION $http_authorization;
    fastcgi_param REQUEST_SCHEME $app_scheme;
    fastcgi_param HTTPS $fastcgi_https;
    fastcgi_pass $php_upstream;
    # Keep in sync with max_execution_time in docker/php/app.ini.
    fastcgi_read_timeout 90s;
}

