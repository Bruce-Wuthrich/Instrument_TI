# Déploiement en préproduction (VPS, Docker Compose)

> Procédure **préparée mais non exécutée** (étape 13 de `PLAN.md`) : aucun VPS n'existe encore. Les fichiers (`compose.prod.yaml`, `compose.demo.yaml`, `docker/Dockerfile.prod`, `docker/caddy/`, `docker/nginx/prod.conf`, `docker/php/prod*.{ini,conf}`, `.env.prod.example`) sont prêts ; les commandes ci-dessous sont lancées **par l'utilisateur sur le serveur**. Voir aussi [`docker-setup.md`](docker-setup.md) (dev) et [`github-actions.md`](github-actions.md) (CI).

**Prérequis de gouvernance** : ne déployer qu'après un passage de l'agent `auditeur-securite` sur la version à déployer (CLAUDE.md §4.5).

## 1. Architecture

```
Internet ──80/443──> caddy (TLS Let's Encrypt, HSTS) ──> nginx (statique + /uploads) ──FastCGI──> php (php-fpm, APP_ENV=prod)
          IPv4 seul      [réseau front]                      [front + back]                          │
                                                              worker (messenger:consume async scheduler_default) ────┤  [réseau back]
                                                              database (MariaDB 11.4, privée) <────┘
                                                              mailer (Mailpit) : 127.0.0.1:8025 de l'hôte, tunnel SSH
```

**Deux réseaux Docker** : `front` (caddy, nginx) et `back` (nginx, php, worker, database, mailer, demo). Caddy n'atteint que nginx : une faille du frontal ne donne pas d'accès direct à PHP, à la base ni à Mailpit. nginx est le seul service sur les deux réseaux. MariaDB n'accepte `root` que depuis `localhost` (`MARIADB_ROOT_HOST: localhost`, donc dans le conteneur) : aucun client du réseau `back` ne peut se connecter en root, même avec le mot de passe ; l'application utilise l'utilisateur `app`.

**Code en lecture seule** : dans l'image `php`, le code (`bin`, `config`, `src`, `vendor`, `public`, ...) appartient à `root:root` (dossiers 0755, fichiers 0644). Seuls `var/`, `public/uploads` et `public/media` appartiennent à `www-data`. Une faille d'exécution de code dans PHP ne peut donc pas réécrire le code de l'application. L'image d'exécution ne contient ni `git`, ni `unzip`, ni Composer (présents seulement dans les étapes `build` et `demo`).

| Service | Rôle | Exposition |
|---------|------|------------|
| `caddy` | Frontal HTTPS : certificat Let's Encrypt automatique, redirection HTTP -> HTTPS, HSTS, en-têtes `X-Forwarded-*` | **80, 443** (seuls ports publics, liés à `0.0.0.0` : IPv4 seulement) |
| `nginx` | Sert `public/` (assets compilés), `/uploads/` et `/media/` (images `jpg`, `jpeg`, `png`, `webp`, `gif`, `avif` seulement, 404 pour tout le reste) ; relaie `index.php` à PHP-FPM ; en-têtes de sécurité ; journal d'accès avec l'IP cliente | aucune (réseau Docker) |
| `php` | PHP-FPM 8.5, image de prod : `composer install --no-dev`, `APP_ENV=prod`, `APP_DEBUG=0`, assets compilés, cache chauffé, `prod.ini` | aucune |
| `worker` | `messenger:consume async scheduler_default` : envoi des emails asynchrones et planification (annulation des commandes expirées, ADR 0007), un seul réplica, relancé par Docker | aucune |
| `database` | MariaDB 11.4 | aucune |
| `mailer` | Mailpit **privé** : capture tous les emails (rien n'est envoyé à l'extérieur) | `127.0.0.1:8025` de l'hôte |
| `demo` | Fixtures de démo (dépendances de dev) : `compose.demo.yaml` (fichier séparé), `run --rm` uniquement, ne reste jamais lancé | aucune |

Pas de phpMyAdmin. Aucun bind mount du code : tout est dans les images (le serveur n'a besoin que des fichiers de configuration du dépôt).

Volumes persistants : `database_data` (base), `uploads` (`public/uploads/` : images produit et copies de commande), `media` (miniatures Liip, régénérables), `mailpit_data`, `caddy_data` (certificats : à sauvegarder ou conserver), `caddy_config`.

**Choix HTTPS : Caddy en frontal** (plutôt que certbot + nginx) : obtention et renouvellement automatiques des certificats sans cron ni script, configuration de 10 lignes (`docker/caddy/Caddyfile`), nginx reste inchangé (HTTP interne). Alternative possible : certbot en mode `standalone` ou `webroot` et nginx en écoute sur 443 ; plus de pièces mobiles, non retenue.

## 2. Préparer le serveur

Système : Debian 13 ou Ubuntu 24.04 LTS, 2 vCPU / 2 Go de RAM minimum. En tant que root (une seule fois) :

```bash
# Mises à jour et paquets de base
apt update && apt upgrade -y && apt install -y ufw git curl ca-certificates

# Utilisateur non root pour le déploiement (clé SSH copiée depuis root, puis connexion root désactivée)
adduser --disabled-password --gecos "" deploy
mkdir -p /home/deploy/.ssh && cp ~/.ssh/authorized_keys /home/deploy/.ssh/ && chown -R deploy:deploy /home/deploy/.ssh
chmod 700 /home/deploy/.ssh && chmod 600 /home/deploy/.ssh/authorized_keys

# Docker Engine + plugin Compose (dépôt officiel Docker : suivre https://docs.docker.com/engine/install/ pour la distribution)
usermod -aG docker deploy        # attention : le groupe docker équivaut à root sur la machine

# (le durcissement SSH est fait à part, ci-dessous, avec test avant rechargement)
```

**Durcissement SSH** (clés uniquement, pas de connexion root). Dans un fichier à part, nommé `00-` pour être lu **en premier** : `sshd` retient la première valeur rencontrée pour chaque option, et les images de VPS posent souvent `PasswordAuthentication yes` dans `/etc/ssh/sshd_config.d/50-cloud-init.conf` ; modifier seulement `sshd_config` serait donc sans effet.

```bash
# 1. Vérifier d'abord que la connexion par clé en « deploy » fonctionne (nouveau terminal : ssh deploy@<ip>) et que
#    deploy peut faire sudo (ou garder root joignable par la console du fournisseur en secours).
# 2. Écrire le fichier de durcissement
cat > /etc/ssh/sshd_config.d/00-durcissement.conf <<'EOF'
PermitRootLogin no
PasswordAuthentication no
KbdInteractiveAuthentication no
EOF
# 3. Contrôler la syntaxe, puis la configuration EFFECTIVE (doit afficher no / no / no)
sshd -t && sshd -T | grep -Ei '^(permitrootlogin|passwordauthentication|kbdinteractiveauthentication) '
# 4. Recharger (les sessions ouvertes restent actives)
systemctl reload ssh
```

**Garder la session root ouverte pendant le test** : dans un AUTRE terminal, vérifier que `ssh deploy@<ip>` (clé) fonctionne, que `ssh root@<ip>` est refusé (`Permission denied (publickey)`) et que `ssh -o PubkeyAuthentication=no deploy@<ip>` est refusé. Ne fermer la session d'origine qu'une fois ces trois essais concluants ; en cas d'erreur, supprimer `00-durcissement.conf` depuis cette session et recharger.

Pare-feu (`ufw`) : n'autoriser que SSH et le web.

```bash
ufw default deny incoming && ufw default allow outgoing
ufw allow OpenSSH && ufw allow 80/tcp && ufw allow 443/tcp && ufw allow 443/udp
ufw enable
```

Note : Docker publie les ports en contournant `ufw` ; c'est sans conséquence ici car `compose.prod.yaml` ne publie que `80`, `443` et `127.0.0.1:8025` (loopback). Ne jamais ajouter de `ports:` sur `database` ni `php`. Vérifier : `ss -tlnp` (rien d'autre que 22, 80, 443 et 127.0.0.1:8025 ; 80 et 443 en `0.0.0.0` seulement).

Domaine : créer l'enregistrement DNS `A` du nom choisi vers l'IP du VPS **avant** le premier démarrage (Let's Encrypt valide le domaine). **Ne pas créer d'enregistrement `AAAA`** (voir ci-dessous).

**IPv6 : décision et raison.** `compose.prod.yaml` publie 80 et 443 sur `0.0.0.0` (IPv4 seulement). Par défaut, Docker publie aussi en IPv6 (`[::]`) mais via son proxy utilisateur, qui relaie la connexion depuis l'adresse de la passerelle du réseau : Caddy verrait alors une IP interne unique à la place du client. Conséquences : limiteurs de débit (connexion, inscription, paiement) partagés entre tous les clients IPv6, journaux inexploitables, et contournement de toute restriction par IP. Les pare-feu `ufw` / `ip6tables` ne protègent pas non plus ces ports publiés par Docker. Deux solutions existaient :

1. activer `enable_ipv6` sur le réseau Compose ; cela exige que le démon Docker soit configuré pour l'IPv6 (`/etc/docker/daemon.json` : `"ipv6": true`, `"fixed-cidr-v6"` et, selon la version, `"ip6tables": true`), un préfixe IPv6 routé vers le VPS, et un test depuis un client IPv6 réel : plus de pièces mobiles, dépendant du fournisseur ;
2. **retenue, la plus sûre** : ne publier qu'en IPv4 et ne pas déclarer d'enregistrement `AAAA`. Le site n'est alors joignable qu'en IPv4 (les clients IPv6 passent par leur double pile ou leur NAT64, sans effet visible pour la démonstration).

Avant de créer un jour un `AAAA` : configurer le démon Docker pour l'IPv6, activer `enable_ipv6` sur le réseau `front` et publier aussi en `[::]:443`, puis tester **depuis un client IPv6** (`curl -6 -sI https://<domaine>/`), et vérifier dans le journal de Caddy (`dcp logs caddy`) que `remote_ip` est bien l'adresse IPv6 du client et non celle de la passerelle Docker. Tant que ce n'est pas le cas, pas de `AAAA`. Vérification côté serveur : `ss -tlnp | grep -E ':(80|443) '` ne doit montrer que des écoutes IPv4 (`0.0.0.0`).

## 3. Récupérer le code

Se connecter en `deploy` :

```bash
git clone https://github.com/Bruce-Wuthrich/Instrument_TI.git ~/instruments_TI
cd ~/instruments_TI
git checkout main            # ou le tag / la branche à déployer
```

Dépôt privé : utiliser une clé de déploiement en lecture seule (`ssh-keygen`, puis *Settings > Deploy keys* sur GitHub) et l'URL SSH.

## 4. Variables d'environnement du serveur

```bash
cp .env.prod.example .env.prod.local
chmod 600 .env.prod.local
# Générer les secrets, puis les coller dans le fichier :
openssl rand -hex 32     # APP_SECRET
openssl rand -hex 24     # MARIADB_PASSWORD, puis MARIADB_ROOT_PASSWORD (une valeur différente chacun)
nano .env.prod.local
```

À renseigner : `APP_DOMAIN`, `ACME_EMAIL`, `TRUSTED_HOSTS` (regex, ex. `^preprod\.exemple\.fr$`), `APP_SECRET`, `MARIADB_PASSWORD`, `MARIADB_ROOT_PASSWORD`. Les mots de passe en hexadécimal évitent tout encodage dans `DATABASE_URL`. `DEMO_PASSWORD` n'est requis que pour charger les fixtures (§9) et `DEMO_BASIC_AUTH_USER` / `DEMO_BASIC_AUTH_HASH` sont facultatives (§9). `APP_FAKE_PAYMENT_ENABLED` : `1` (défaut) laisse le paiement factice disponible en préproduction de démonstration ; `0` coupe `/paiement/*` (404). `ORDER_PAYMENT_TTL` (facultative) : délai de paiement d'une commande, durée ISO 8601 de `PT5M` à `P7D` inclus, en jours / heures / minutes seulement (mois et années refusés), nombre entier de minutes (défaut `PT24H`, soit 24 heures ; exemples `PT2H`, `P2D`) ; au-delà, la commande `pending_payment` est annulée par la tâche planifiée (§8.1). Une valeur invalide fait échouer le calcul des échéances (erreur explicite, jamais de repli silencieux) : vérifier avec `dcp logs worker`.

Paiement (ADR 0010) : `APP_PAYMENT_GATEWAY` (`fake` par défaut ; `stripe` pour Stripe en mode test). Avec `stripe` : `STRIPE_SECRET_KEY` (`sk_test_…`) et `STRIPE_WEBHOOK_SECRET` (`whsec_…`, secret du point de terminaison webhook, §8.2) sont obligatoires, `sk_live_` est refusée par l'application, et `ORDER_PAYMENT_TTL` doit valoir au moins `PT1H`. `APP_STRIPE_INSTANCE` (identifiant d'instance, métadonnée Stripe) : voir §8.2 ; transmise au conteneur par `compose.prod.yaml` (`x-php-env`) ; vide, la valeur par défaut (empreinte de `DEFAULT_URI`) s'applique. Après modification de `.env.prod.local` : `dcp up -d php worker`.

**Secrets : choix retenu = variables d'environnement du serveur** (`.env.prod.local`, droits `600`, non versionné, exclu des images par `.dockerignore`), plutôt que le coffre `secrets:set` de Symfony : ce dernier exige de conserver et de transmettre une clé de déchiffrement (`prod.decrypt.private.php`) en plus des secrets, sans gain réel pour un seul serveur. `APP_SECRET` n'est jamais dans une image ni dans Git. Régénérer `APP_SECRET` invalide les sessions et jetons CSRF en cours, ainsi que les liens de réinitialisation du mot de passe encore valables (`APP_SECRET` est la clé du HMAC de leur empreinte, ADR 0008 ; le client refait simplement une demande) — sans conséquence en préproduction.

Pour toutes les commandes suivantes, un alias évite de répéter les options :

```bash
alias dcp='docker compose -f compose.prod.yaml --env-file .env.prod.local'
```

(Variante permanente : `export COMPOSE_FILE=compose.prod.yaml COMPOSE_ENV_FILES=.env.prod.local`.) Ne **pas** combiner `compose.prod.yaml` avec `compose.yaml` (stack de dev).

## 5. Construire et démarrer

```bash
dcp config -q                 # valide le fichier et les variables obligatoires (échoue si l'une manque)
dcp build                     # construit php, nginx (et le worker, qui réutilise l'image php)
dcp up -d database            # base seule d'abord
dcp run --rm php php bin/console doctrine:migrations:migrate -n    # migrations (voir §6)
dcp up -d                     # démarre caddy, nginx, php, worker, database, mailer
dcp ps                        # tous les services doivent être « running » / « healthy »
```

Le build télécharge les paquets Composer et les bibliothèques JS de l'importmap (`importmap:install`) : le serveur doit sortir sur Internet. Il échoue si le code de prod dépend d'un paquet de dev : c'est le même contrôle que le job `images-prod` de la CI.

Vérifications (remplacer le domaine) :

```bash
curl -sI https://preprod.exemple.fr/ | head -20          # 200, Strict-Transport-Security, pas de « Server: nginx/x.y » ni X-Powered-By
curl -sI http://preprod.exemple.fr/ | head -3            # 308 vers https
curl -s -o /dev/null -w '%{http_code}\n' https://preprod.exemple.fr/admin   # 302 vers /connexion
dcp logs -f php worker caddy                             # journaux (Symfony prod écrit en JSON sur stderr)
```

## 6. Migrations

Toujours via les migrations (jamais `doctrine:schema:update --force`) :

```bash
dcp run --rm php php bin/console doctrine:migrations:migrate -n
dcp run --rm php php bin/console doctrine:migrations:status
```

La première migration crée aussi la table `messenger_messages` utilisée par le worker. Avant une mise à jour qui contient une migration, **sauvegarder la base** (§10).

## 7. Premier compte administrateur

Les fixtures ne doivent pas servir à créer l'administrateur d'une préproduction accessible : leurs comptes ont le mot de passe public `password`. Procédure sûre :

1. S'inscrire sur `https://<domaine>/inscription` avec une adresse réelle et un mot de passe fort.
2. Promouvoir le compte avec la commande console (pas de SQL à la main) :

```bash
dcp run --rm php php bin/console app:user:promote vous@exemple.fr
```

(Avec la stack lancée : `dcp exec php php bin/console app:user:promote vous@exemple.fr`.) La commande `app:user:promote <email>` ajoute `ROLE_ADMIN` au compte existant. Le changement de mot de passe d'un compte : `app:user:password <email>` (voir §9).

## 8. Mailpit privé (emails de préproduction)

Tous les emails (confirmation de commande) sont capturés par Mailpit ; rien ne part vers Internet. L'interface est liée au `127.0.0.1` du serveur : depuis le poste de l'utilisateur, ouvrir un tunnel SSH :

```bash
ssh -N -L 8025:127.0.0.1:8025 deploy@<ip-ou-domaine-du-vps>
# puis ouvrir http://localhost:8025 dans le navigateur local
```

Le SMTP (`1025`) n'est pas publié : seuls les conteneurs du projet y accèdent. Si le tunnel n'est plus nécessaire, couper avec `Ctrl+C`.

Le worker `worker` doit tourner pour que les emails arrivent (envoi asynchrone en prod) : `dcp ps worker`, `dcp logs worker`. Messages en échec : `dcp run --rm php php bin/console messenger:failed:show`.

### 8.1 Commandes expirées (planification)

Le worker consomme aussi le transport `scheduler_default` : `App\Scheduler\MainSchedule` lance `app:orders:cancel-expired` toutes les 15 minutes (ADR 0007). Une commande `pending_payment` plus ancienne que `ORDER_PAYMENT_TTL` (`createdAt` + TTL) passe en `cancelled`, avec un e-mail de notification dans Mailpit (§8). Aucun montant n'est débité : la commande ne peut plus être payée, le client peut repasser commande.

```bash
dcp exec php php bin/console debug:scheduler                                # planning et prochain passage
dcp exec php php bin/console app:orders:cancel-expired --dry-run            # commandes qui seraient annulées (aucune modification)
dcp exec php php bin/console app:orders:cancel-expired                      # annulation manuelle (même traitement que le planning)
dcp logs --tail=100 worker                                                  # passages et erreurs
```

- **Un seul réplica du worker** : ne jamais lancer `dcp up -d --scale worker=N`. Plusieurs workers ne sont pas dangereux (traitement idempotent, verrous) mais font des passages en double ; au-delà d'un worker, il faudrait un verrou partagé (`->lock()` du Scheduler).
- Le worker s'arrête volontairement après 1 h (`--time-limit`) : Docker le relance (`restart: always`). Le planning n'est pas rattrapé à l'arrêt : le passage suivant traite toutes les commandes expirées.
- Un passage en erreur technique est journalisé ; le passage suivant reprend les commandes restantes.

### 8.2 Paiement Stripe en mode test (webhook)

Activé seulement si `APP_PAYMENT_GATEWAY=stripe` (§4). Le paiement n'est confirmé que par le webhook signé ; le retour du client depuis Checkout n'applique rien (ADR 0010).

- **Point de terminaison** : `https://<domaine>/webhook/stripe` (POST, JSON, signature `Stripe-Signature`, corps de 256 Kio au plus). À déclarer dans le **tableau de bord Stripe de test**, avec les événements `checkout.session.completed` et `checkout.session.expired`. Le secret `whsec_…` affiché par Stripe pour ce point de terminaison va dans `STRIPE_WEBHOOK_SECRET` de `.env.prod.local`.
- **Caddy** : la protection HTTP Basic (§9 et `docker/caddy/Caddyfile`) **exclut** `/webhook/stripe`, car Stripe ne s'authentifie pas (la signature suffit). Ne pas le retirer de l'exclusion.
- **Réponses** : signature absente, invalide ou secret non configuré = 406 (message neutre) ; corps trop grand = 413. Un événement signé est mis en file (transport `stripe_webhooks`) et le worker le traite ; sans worker, rien ne se passe.
- **Un compte ou une sandbox Stripe par environnement** (recommandé). Si plusieurs environnements partagent un même compte de test, chacun doit avoir un `APP_STRIPE_INSTANCE` distinct : Stripe relaie alors tous les événements du compte, et chaque instance ignore les paiements d'une autre. Sans `APP_STRIPE_INSTANCE`, l'identifiant par défaut est une empreinte de `DEFAULT_URI` (donc du domaine) : deux domaines différents restent distincts, mais deux environnements sur le même domaine ne le seraient pas.
- **Remboursements automatiques** : un paiement qui ne peut pas être appliqué (commande expirée, annulée, déjà payée, stock insuffisant, montant ou devise incohérents) est remboursé automatiquement (état `refund_pending`, puis `refunded`). Les paiements sans commande de confiance (`manual_review`) ne sont **jamais** remboursés automatiquement : à traiter à la main dans le tableau de bord Stripe de test. Les `refund_pending` sont repris toutes les 15 minutes (`app:stripe:retry-pending-refunds`).
- **Purge des messages `failed`** : ne jamais purger les messages en échec de Messenger sans vérifier d'abord les événements `refund_pending` (un remboursement qui n'a pas encore abouti serait perdu de vue). Contrôle :

```bash
dcp exec php php bin/console doctrine:query:sql "SELECT event_id, outcome, refund_reason, created_at FROM stripe_processed_events WHERE outcome IN ('refund_pending', 'refund_failed', 'manual_review') ORDER BY created_at"
dcp exec php php bin/console messenger:failed:show
```

- **Vérification** : après un paiement de test (carte `4242 4242 4242 4242`), la commande passe en `paid` et l'e-mail de confirmation apparaît dans Mailpit (tunnel SSH, §8). Les journaux du webhook : `dcp logs worker` (jamais le corps ni la signature).

## 9. Données de démonstration (optionnel)

Les fixtures (Foundry + `doctrine-fixtures-bundle`) sont des dépendances de **dev**, absentes de l'image `php`. Solution retenue : une image dédiée (cible `demo` de `docker/Dockerfile.prod`) et un fichier Compose **séparé**, `compose.demo.yaml`, à combiner avec `compose.prod.yaml`. Fichier séparé et non profil : Compose interpole les variables de tous les services, même d'un profil inactif, et `DEMO_PASSWORD` (obligatoire) bloquerait toutes les commandes de la stack normale.

**Mot de passe de démo obligatoire.** Les comptes `admin@instruments.test` et `client@instruments.test` n'ont plus de mot de passe public : ils reçoivent celui de la variable `DEMO_PASSWORD` de `.env.prod.local` (12 caractères minimum, jamais `password`, à générer par `openssl rand -base64 18`). Sans cette variable, Compose refuse de lancer le service `demo` (`DEMO_PASSWORD manquant`). Le service `demo` fixe aussi `DEMO_STRICT=1` (il tourne en `APP_ENV=dev` ; sans cette variable le garde-fou des fixtures accepterait `password`). Le chargement des fixtures **échoue** si `DEMO_PASSWORD` est absent, trop court (< 12 caractères) ou égal à `password`, et **échoue toujours en `APP_ENV=prod`**.

```bash
alias dcpd='docker compose -f compose.prod.yaml -f compose.demo.yaml --env-file .env.prod.local'
# ATTENTION : doctrine:fixtures:load VIDE la base (toutes les tables) et recrée les données de démo, y compris public/uploads/products/
dcpd run --rm demo php bin/console doctrine:fixtures:load -n
docker image rm instruments_ti_preprod-demo        # libère l'espace de l'image de démo
```

- **Uniquement `run --rm`.** Le service ne doit jamais rester lancé : sa commande par défaut échoue exprès (message d'usage, code 1), `restart: "no"`, et il n'est dans aucun fichier lu par `dcp`. Ne jamais faire `dcpd up` (l'image contient les dépendances de dev et des outils de construction).
- À ne faire que sur une préproduction **sans données à conserver**.
- **Changer le mot de passe des comptes de démo plutôt que les supprimer** : `dcp run --rm php php bin/console app:user:password admin@instruments.test` (saisie interactive masquée ; ajouter `-t` à `run` si le terminal n'est pas alloué ; idem pour `client@instruments.test`). Variante : `app:user:password <email> --generate` génère un mot de passe de 24 caractères affiché une seule fois. Avec la stack lancée, `dcp exec php php bin/console app:user:password <email>` fonctionne aussi. Les commandes de démo (commandes, produits) restent ainsi cohérentes ; supprimer un compte ayant des commandes est de toute façon interdit par le modèle.
- **Protection facultative du site** : pour restreindre l'accès tant que les comptes de démo existent, renseigner dans `.env.prod.local` `DEMO_BASIC_AUTH_USER` et `DEMO_BASIC_AUTH_HASH` (hachage : `docker run --rm caddy:2.11.9-alpine caddy hash-password`, **entre apostrophes** dans le fichier car il contient des `$`), puis `dcp up -d caddy`. Variables vides ou absentes : la protection est **désactivée** et le site reste ouvert, ce qui est voulu pour que les évaluateurs puissent le parcourir sans second mot de passe. Les comptes de démo restent protégés par leur propre mot de passe fort ; l'authentification HTTP n'est qu'une couche en plus.

## 10. Sauvegardes et restauration

Les sauvegardes contiennent des données personnelles (comptes, adresses, commandes, hachages de mots de passe) : elles sont créées dans un dossier privé (`umask 077`, `mkdir -m 700`), **chiffrées** avant de quitter le serveur, et le mot de passe MariaDB ne passe jamais en argument de commande (visible dans la liste des processus) : on utilise la variable `MYSQL_PWD`, avec l'utilisateur applicatif `app` (droits limités à la base `app`, suffisants pour `mariadb-dump --single-transaction`), pas `root`.

Préparation (une fois) : installer `age` (`apt install age`), créer une paire de clés **sur le poste de l'utilisateur** (`age-keygen -o cle-sauvegardes.txt`) et ne copier sur le serveur que la clé **publique** (ligne `age1...`) ; la clé privée reste hors serveur (gestionnaire de mots de passe) : un serveur compromis ne permet pas de relire les sauvegardes.

```bash
umask 077
mkdir -m 700 -p ~/sauvegardes
AGE_PUB='age1...'     # clé publique du destinataire
dcp exec -T database sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" mariadb-dump -u"$MARIADB_USER" --single-transaction --routines "$MARIADB_DATABASE"' \
  | gzip | age -r "$AGE_PUB" > ~/sauvegardes/base-$(date +%F_%H-%M).sql.gz.age
```

Images téléversées (volume `uploads`) :

```bash
docker run --rm -v instruments_ti_preprod_uploads:/data:ro alpine tar czf - -C /data . \
  | age -r "$AGE_PUB" > ~/sauvegardes/uploads-$(date +%F_%H-%M).tar.gz.age
```

Exemple de `crontab -e` (chaque nuit à 3 h, 14 jours conservés ; `umask 077` et clé publique en dur, jamais de secret) :

```
0 3 * * * umask 077; cd ~/instruments_TI && docker compose -f compose.prod.yaml --env-file .env.prod.local exec -T database sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" mariadb-dump -u"$MARIADB_USER" --single-transaction "$MARIADB_DATABASE"' | gzip | age -r age1... > ~/sauvegardes/base-$(date +\%F).sql.gz.age && find ~/sauvegardes -mtime +14 -delete
```

Copier régulièrement `~/sauvegardes` **hors du serveur** (`rsync`, `scp`) : seuls les fichiers `.age` quittent la machine. Restauration de la base (sur un poste ou le serveur disposant de la clé privée) :

```bash
age -d -i cle-sauvegardes.txt ~/sauvegardes/base-AAAA-MM-JJ.sql.gz.age | gunzip \
  | dcp exec -T database sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" mariadb -u"$MARIADB_USER" "$MARIADB_DATABASE"'
```

Restauration des uploads : `age -d -i cle-sauvegardes.txt uploads-....tar.gz.age | docker run --rm -i -v instruments_ti_preprod_uploads:/data alpine tar xzf - -C /data`, puis `dcp run --rm --user root php chown -R www-data:www-data public/uploads public/media`. Les miniatures (`media`) se régénèrent seules. Sauvegarder aussi `.env.prod.local` (hors serveur, dans un gestionnaire de mots de passe) : sans lui, la restauration est impossible. Alternative à `age` : `gpg --encrypt --recipient <clé>` (même principe, clé publique seule sur le serveur).

## 11. Mettre à jour

```bash
cd ~/instruments_TI
# 1. Sauvegarde de la base (§10)
git fetch --tags && git checkout <tag-ou-branche> && git pull --ff-only
dcp build                                   # reconstruit les images (nouveau code, nouvelles dépendances)
dcp run --rm php php bin/console doctrine:migrations:migrate -n
dcp up -d                                   # recrée les conteneurs dont l'image a changé
dcp ps && curl -sI https://<domaine>/ | head -1
docker image prune -f                       # supprime les anciennes images non utilisées
```

Retour arrière : `git checkout <version précédente>`, `dcp build`, `dcp up -d` ; si une migration a modifié le schéma, restaurer d'abord la sauvegarde de la base (§10) ou écrire la migration inverse (`doctrine:migrations:migrate prev`).

`dcp up -d` recrée aussi le worker (même image que `php`) : le nouveau code est donc pris en compte sans étape supplémentaire.

Les images de base (`php:8.5-fpm`, `mariadb:11.4`, `caddy`, `mailpit`) sont rafraîchies par `dcp build --pull` et `dcp pull` ; les versions de Caddy et Mailpit sont épinglées dans `compose.prod.yaml` (mise à jour volontaire).

## 12. Ce qui reste à valider sur un vrai serveur

Aucun de ces points n'a pu être exécuté sur un serveur (pas de VPS) :

- obtention du certificat Let's Encrypt (DNS, ports 80/443 joignables) et en-têtes réels (`curl -sI`) ;
- prise en compte de `trusted_proxies` / `trusted_hosts` : l'IP vue par Symfony (limiteurs de débit) doit être celle du client, pas celle de Caddy ; tester un hôte falsifié : `curl -sk -H 'Host: autre.exemple' https://<ip>/` doit renvoyer 400 ;
- cookie de session `Secure` + `HttpOnly` (outils du navigateur) et fonctionnement de la connexion ;
- envoi d'un email de commande via le worker, visible dans Mailpit par tunnel SSH ;
- annulation automatique : une commande de test créée avec `ORDER_PAYMENT_TTL=PT5M` (dans `.env.prod.local`, puis `dcp up -d php worker`) est annulée au passage suivant du planning (`dcp logs worker`), avec son e-mail, puis remettre la valeur par défaut ;
- téléversement d'une image dans l'administration (limites 4 Mo / 24 Mo de `prod.ini` et `client_max_body_size`) et affichage des miniatures `/media/cache/...` ;
- durcissement SSH (`sshd -T`, essais depuis un second terminal), pare-feu `ufw` et `ss -tlnp` ;
- absence de réponse IPv6 (`curl -6` doit échouer tant qu'aucun `AAAA` n'existe) ; si un `AAAA` est créé plus tard, `remote_ip` du journal Caddy doit être l'IP IPv6 du client ;
- jeton de réinitialisation du mot de passe masqué (`***`) dans `dcp logs caddy` (filtre `format filter`, champs `request>uri` et `Referer`) et `dcp logs nginx` (`map` de `docker/nginx/prod.conf`) : demander un lien, l'ouvrir, puis vérifier qu'aucun jeton de 40 caractères n'apparaît. Les journaux restent sensibles (IP, URL, agents) : accès restreint, rotation et durée de conservation limitées ;
- jeton masqué aussi dans les journaux Symfony (`dcp logs php`, JSON sur `stderr`, publiés par `fingers_crossed` lors d'une erreur) : `route_parameters.token` et `request_uri` valent `***` pour le segment du jeton (processeur `App\Log\ResetPasswordTokenProcessor`) ;
- un seul en-tête `Referrer-Policy: no-referrer` sur la redirection qui retire le jeton (`curl -sI https://<domaine>/fr/reinitialiser-mot-de-passe/abc`), et `strict-origin-when-cross-origin` sur les autres pages ;
- IP cliente réelle dans `dcp logs caddy` (champ `remote_ip`) et `dcp logs nginx` (premier champ) depuis un client externe ;
- protection HTTP Basic de Caddy avec un vrai hachage (variables renseignées : 401 sans identifiants, 200 avec ; variables vides : 200) ;
- webhook Stripe de test joignable en HTTPS (`curl -s -o /dev/null -w '%{http_code}' -X POST https://<domaine>/webhook/stripe` doit répondre 406, sans identifiants Basic, Caddy ne l'exige pas) puis un paiement de test de bout en bout (§8.2) ;
- sauvegarde chiffrée (`age`) et restauration réelles.

## 13. Réserves de sécurité connues (à traiter avant une vraie production)

- **CSP** : seules des directives non bloquantes sont appliquées (`frame-ancestors`, `object-src`, `base-uri`, `form-action`) ; la politique stricte est en `Report-Only`. Les nonces demandent du code applicatif (importmap inline d'AssetMapper, scripts Twig) : non réalisés ici.
- **HSTS** : `max-age=31536000` sans `includeSubDomains` ni `preload` (à ajouter seulement en production définitive).
- **Paiement factice** : `APP_FAKE_PAYMENT_ENABLED=1` par défaut dans `compose.prod.yaml` (préproduction de démonstration) ; mettre `0` dès que le site n'est plus une démonstration.
- **Stripe** : mode test uniquement (clés `sk_test_` / `whsec_`, `sk_live_` refusée). Les remboursements automatiques et les `manual_review` restent des opérations à surveiller (§8.2) ; aucun passage en mode production (`sk_live_`) n'est prévu par cette stack. Le remboursement depuis le back-office passe par la passerelle qui a encaissé la commande (`PaymentGatewayInterface::refund()`).
- **Limiteurs de débit** (inscription, POST `/commande`, `/paiement/*` : 10/min, clé = utilisateur connecté, IP en repli ; modification du compte : `account_update`, 5 POST par 15 min et par page, `account_password_failures`, 20 échecs du mot de passe actuel par 24 h, clé = utilisateur connecté) : état dans `cache.rate_limiter`, cache sur fichiers du conteneur ; suffisant avec un seul conteneur `php`, un cache partagé (volume ou Redis) serait nécessaire avec plusieurs. L'IP de repli dépend de `trusted_proxies` (§12).
- **Comptes de démo** : mot de passe obligatoire et choisi par l'opérateur (`DEMO_PASSWORD`), à changer avec `app:user:password` ; protection HTTP Basic facultative ; voir §9.
- Pas de supervision ni d'alertes (hors périmètre de la préparation).

## 14. Dépannage

| Symptôme | Cause probable | Action |
|----------|----------------|--------|
| `dcp config` : « manquant » | Variable absente de `.env.prod.local` | Compléter le fichier (voir `.env.prod.example`) |
| `Environment variable not found: "TRUSTED_HOSTS"` | Commande lancée sans `--env-file` (hors Compose) | Passer par `dcp` |
| Réponse 400 « Untrusted Host » | `TRUSTED_HOSTS` ne correspond pas au domaine | Corriger la regex, `dcp up -d php worker` |
| Caddy : échec d'obtention du certificat | DNS non propagé, ports 80/443 fermés | `dcp logs caddy`, vérifier DNS et `ufw` ; limites Let's Encrypt (essais : utiliser l'AC de test) |
| 502 Bad Gateway | `php` arrêté ou démarrage en cours | `dcp ps`, `dcp logs php` |
| Aucun email dans Mailpit | `worker` arrêté ou messages en échec | `dcp logs worker`, `messenger:failed:show` |
| Webhook Stripe refusé (406) ou trop gros (413), commande toujours `pending_payment` | `STRIPE_WEBHOOK_SECRET` différent de celui du point de terminaison, en-tête absent, corps > 256 Kio | Comparer le secret au tableau de bord Stripe de test, puis `dcp up -d php worker` ; journal sans corps ni signature (§8.2) |
| Commande payée sur Stripe mais non confirmée | `worker` arrêté : le message attend dans `stripe_webhooks` | `dcp ps worker`, `dcp logs worker`, `messenger:failed:show` (§8.2) |
| `ORDER_PAYMENT_TTL` refusé avec Stripe | Durée inférieure à `PT1H` avec `APP_PAYMENT_GATEWAY=stripe` | Corriger la variable, `dcp up -d php worker` |
| Commande `manual_review` (paiement non remboursé) | Commande inconnue, session incohérente, instance différente | Traiter à la main dans le tableau de bord Stripe de test (§8.2) |
| Commandes `pending_payment` non annulées après leur délai | `worker` arrêté, planning absent | `dcp exec php php bin/console debug:scheduler`, `dcp logs worker`, `app:orders:cancel-expired --dry-run` (§8.1) |
| `dcpd run demo` : « DEMO_PASSWORD manquant » | Variable absente de `.env.prod.local` | La renseigner (12 caractères minimum), voir §9 |
| Images introuvables / 403 à l'écriture | Volume `uploads` créé en root (déploiement antérieur) | `dcp run --rm --user root php chown -R www-data:www-data public/uploads public/media` |
| Erreur 500 sans détail | Normal en prod (`APP_DEBUG=0`) | `dcp logs php` (JSON) et `var/log/admin_prod.log` dans le conteneur |
