#!/bin/bash
# EC2 User Data for the FIRST web server (Amazon Linux 2023).
# Installs Apache + PHP + MariaDB client. App files are copied afterwards (see README step 4).
dnf update -y
dnf install -y httpd php php-fpm php-mysqlnd php-pdo mariadb105
rm -f /var/www/html/index.html
systemctl enable --now php-fpm httpd
