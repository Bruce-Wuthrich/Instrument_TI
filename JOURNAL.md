# Journal entre claude et moi

> ce fichier ne doit pas être suivi ni modifié par claude

[Retour au README](README.md)

## feature/01-choice_instruments/

**branch feature/01**

### actions

- on a rempli le 'claude.md' avec nos choix d instruments
**claude**
- shift+tab vers manuel
- /context
- /clear
- /init
- => corriger
- -> ok
- -> modifie plan.md

## etape 2

**branche feature/02**

### actions

- creation du fichier journal.md, qui va lister notre conversation avec claude

**claude**
- doctor
- clear
- context

## etape 3

**branche feature _03**

### actions

**claude**
- on  lance l etape 1 devops
- je commit

## etape 4

**branche feature_04**

### actions

**claude**
- on lance l etape 2  installer symfony
- je commit
- demander les commandes et les access
- on va faire des raccourcis dans wsl

```bash
nano ~/.bashrc
# docker alias
alias dup='docker compose up -d --build'
alias ddo='docker compose down'
alias upgp='docker compose exec php bash'
```

## etape 5

**branche feature_05 bundle**

### action

- claude on lance l etape installer bundle
- dev symfony
    - installe :
- VichUploader et LiipImagine, configuré pour GD puisqu'Imagick n'est pas installé ;
- EasyAdmin 5 ;
- ux-twig-component et ux-live-component, avec une simple vérification d'ux-turbo, déjà présent ;
- workflow ;
- en dépendances de dev, les fixtures et Foundry.
- rajout des categorie violoncelle etc

- je commit

## etape 6

**branche feature_06_model_de_donner**

### action

**claude**
- start du lancement de l etape 6
- en mode manuel accepter beaucoup de chose
- je check l etape 6 pour voir si tout est bon

- je commit

## etape 7

**branche feature_07_donner_de_demo**

### action

**claude**

- start de lancement de l etape 7 avec l agent test
- recheck si tout est bien jusqua l etape 7
- je commit

## etape 8

**branche feature_08_catalogue**

### action

**claude**
- je lance l etape 8
- je me suis mis en auto
- je commit

## etape 9

**branche feature_09_inscription**

### action

**claude**
  - lancement de l etape inscription
  - aucun erreur detecter tout est bien crf etc
  - je donne au devops
- M3 : aucun en-tête de sécurité HTTP. Sans lui, un site tiers peut afficher la boutique dans un cadre invisible et faire cliquer l'utilisateur à son insu. À traiter avant le paiement (étape 10).
- M4 : les ports de dev sont ouverts à tout le réseau, et phpMyAdmin se connecte sans mot de passe. Les restreindre à 127.0.0.1 est plus sûr. Il faudra vérifier que tu y accèdes toujours depuis Windows.
  - je commit
  - j ecris enrigistre en memoire l etat actuel du projet pour une prochaine session

## etape 10

**branche feature_10_panier**

### action

**claude**
- avant de lancer j ai importer le projet via git
- j ai demander a claude de check si tout est bien
- il a repondu manque le clé dans le env.local il recrée un
- installe composer et lance le verificateur
- je check si tout est bien  connecter admin avec le psw
- reussi a se connecter je passe a l etape suivant
- lancement de l etape panier
- le dev-symfony  code le cartservice
- et apres le testeur check
- je commit

## etape 11

**branche feature_11_order_process**

### action

**claude**
  - je lance l etape d order_process
  - l agent artichecture prend l affaire
  - il demande 4 question choix de livraison pays  reserver l item au payement ou pas et combien de temps avant que la commande sa annuler et le client peut annuler la commande ou pas si en attende de paiement
    - fini
    - le verificateur verifie
    - je commit

## etape 12

**branche feature_12_securité**

### action

**claude**
- je lance letape securité
- dev_symfony code la securité gateway
- il y a le testeur qui teste
  - j ai mis un plafond

- je commit

## etape 13

**branche feature_12_back_office**

## action

  - supression d un doublon de journal
**claude**
  - lance une verification pour voir si tout est bien
  - tout est bon
  - je lance l etape 11
- j ai choisi
  - Commandes:     Expédier + rembourser + annuler (Recommandé)
  - Stock (M4):    Verrou optimiste (Recommandé)
  - Utilisateurs:  Voir + modifier nom et rôles (Recommandé)
  - Catégories:    Oui (Recommandé)
  - je commit

## etape 14

**branche feature_13_test**

## action

**claude**
- lancement de l etape 12

  - APP_SECRET:   Claude le régénère (Recommandé)
  - Images (A2):  Copie dans la commande (Recommandé)
  - je commit

## etape 15

**branche feature_14_ci_github**

## action

**claude**
  - lancement de l etape
- VPS:          Pas encore : préparer seulement (Recommandé)
  - Déploiement:  Docker Compose de prod (Recommandé)
  - Emails:       Mailpit privé (Recommandé)
  - commit
  - demande de test
  - regarde si le ci est vert
    - il y a une erreur
    - je refais un commit
    - je regarde si le ci est vert
    - je commit
- et je pull request

## etape 15

**branch feature_15_translate**

##

**claude**
- lance l etape traduction

  - Adresses:     Préfixe d'URL (Recommandé)
  - Catalogue:    Interface + catalogue
  - Back-office:  Non, français seul (Recommandé)
  - Langues:      EN, ES et NL d'un coup (Recommandé)

  - Chemins:      Traduits
  - Racine:       Langue du navigateur + 404 (Recommandé)
  - Back-office:  Onglets fixes par langue
  - Autres:       Oui, tout accepter
  - on fini plus tot  j ai arreter claude il ecrit dans memory ou il sait arreter
  - je continue plus tard
  - je commit
  - je suis sur mon pc de la maison je pull etc
  - je demande a claude de verifier si tout le projets est bien pas d erreur 
  - je lance l etapes lots 2 
  - je lance lot 3 avec mes deux decisions
  - je lance lot 4 avec mes choix
  - je lance lot 5 pour le back office avec les onglets de traduction
  - je lance lot 6 pour les donnees de demo
  - je lance lot 7 pour les tests
  - je lance lot 8 pour l audit securite
  - je lance lot 9 pour la documentation
  - je lance lot 10 pour la verification finale
  - je demande a hermes de relire les traductions en es et nl
  - hermes corrige les traductions et le vocabulaire de lutherie
  - je choisi imitation ecaille pour l archet de 2010
  - tout les tests passe 708 tests
  - je commit et je push
  - il reste a faire la pull request vers main

## etape 15

**branch feature_17_annulation_commandes**

##

**claude**
   - lancemennt de l etapes annulation de commandes
   - Email client:     Oui, email traduit (Recommandé)
   - Fréquence:        Toutes les 15 minutes (Recommandé)
   - Paiement tardif:  Refuser le paiement (Recommandé)
   - Dev Docker:       Service worker dans compose.yaml (Recommandé)
   - Démo:      Ajouter une commande expirée (Recommandé)
   - Échéance:  Oui, afficher (Recommandé)
   - Motif:     Non, pas maintenant (Recommandé)
   - Délai:     Oui, variable d'env (Recommandé)
   - je pull la derniere version du projet
   - je lance docker
   - le worker redemarre en boucle
   - je demande a claude de verifier le worker docker
   - claude trouve que symfony scheduler manque dans vendor
   - je lance composer install
   - le worker reste demarrer
   - tout les tests ciblés passe 113 tests et 380 assertions

## etape 18

**branch feature_18_mot_de_passe_oublie**

##

**claude**
   - je lance l etape mot de passe oublie
   - je choisi les choix recommander
   - claude ajoute le mot de passe oublie en fr en es en nl et en anglais
   - je demande un audit de securite
   - l audit trouve des problemes avec le jeton et messenger
   - je demande a claude de corriger les problemes
   - l audit trouve que le jeton est encore dans les logs symfony
   - claude masque le jeton dans les logs symfony nginx et caddy
   - claude ajoute des tests
   - tout les tests passe 952 tests et 7262 assertions
   - je redemarre le worker
   - je commit et je push


## etape 19

**branch feature_19_modification_profil**

##

**claude**
   - je lance l etape modification du profil client
   - je choisi les choix recommander
   - claude ajoute deux pages pour modifier le profil et le mot de passe
   - le client peut modifier son prenom son nom son email et son mot de passe
   - je demande les tests et un audit de securite
   - le test trouve une erreur 500 avec un champ vide
   - claude corrige l erreur 500 et les problemes de l audit
   - l audit independant trouve un probleme avec l email de l admin dans la session
   - claude corrige le probleme et ajoute des tests
   - tout les tests passe 1118 tests et 8210 assertions
   - je commit et je push


## etape 20

**branch feature_20_stripe_test**

##

**claude**
   - je lance l etape stripe en mode test
   - je choisi les choix recommander
   - claude garde le paiement factice par defaut
   - claude ajoute stripe checkout avec le webhook signe
   - claude ajoute les remboursements automatique et le remboursement dans le back office
   - aucune vrai cle stripe est ajouter dans le projet
   - je demande les tests et un audit de securite
   - l audit trouve un probleme entre les environnements stripe et les essais de remboursement
   - claude corrige les problemes de l audit et ajoute des tests
   - le worker ecoute async stripe_webhooks et scheduler_default
   - tout les tests passe 1347 tests et 9467 assertions
   - la derniere revue trouve encore un probleme avec plusieurs remboursements partiels
   - je choisis de verifier tout les remboursements stripe a chaque rapprochement
   - claude corrige le probleme et ajoute la pagination de tout les remboursements
   - la revue finale passe
   - tout les tests passe 1427 tests et 9757 assertions
   - je commit et je push
