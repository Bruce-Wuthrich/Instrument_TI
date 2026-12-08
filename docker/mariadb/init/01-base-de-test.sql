-- Base de données des tests PHPUnit (env=test : Doctrine ajoute le suffixe _test à « app »).
-- Exécuté par l'image MariaDB UNIQUEMENT à la première initialisation du volume `database_data`.
-- Pour un volume existant : docker compose exec database mariadb -uroot -p... < docker/mariadb/init/01-base-de-test.sql
-- (l'utilisateur `app` est celui par défaut de compose.yaml ; adapter si MARIADB_USER est modifié).
CREATE DATABASE IF NOT EXISTS app_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON app_test.* TO 'app'@'%';
FLUSH PRIVILEGES;
