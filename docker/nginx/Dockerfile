FROM nginx:1.27-alpine

# Nginx needs only public entry assets; PHP application code remains in the app image.
COPY public /var/www/html/public
COPY docker/nginx/production.conf.template /etc/nginx/templates/default.conf.template
