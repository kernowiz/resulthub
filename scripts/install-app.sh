#!/bin/bash
# Run on the web EC2 from inside the unzipped resulthub-demo folder:  bash scripts/install-app.sh
set -e
sudo cp -r app/* /var/www/html/
sudo chown -R apache:apache /var/www/html
sudo systemctl restart php-fpm httpd
echo "Installed. Test:  curl -s localhost/health.php?deep=1"
