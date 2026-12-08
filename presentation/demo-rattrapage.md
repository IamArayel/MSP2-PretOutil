# Rattrapage Prêt'Outil : déroulé de la démonstration en direct

Huit étapes, dans l'ordre demandé par le jury. Pour chacune : ce qu'il faut afficher, les commandes à taper, le résultat attendu et la phrase à dire.

Chaque bloc de code se copie et se colle tel quel dans le terminal zsh, depuis la racine du projet : aucune valeur à remplacer, aucun commentaire (zsh les refuse par défaut). Les blocs `code -g` ouvrent le fichier à la bonne ligne dans VS Code. Commandes testées le 2026-12-08.

---

## 0. Préparation (avant l'épreuve)

Démarrer la pile :

```zsh
docker compose up -d --wait
```

Charger le jeu d'essai **le jour même** (les dates des réservations sont calculées à partir du jour du chargement) :

```zsh
docker compose exec php bin/console doctrine:fixtures:load --no-interaction --em=proprietaire
```

Débloquer les comptes, au cas où :

```zsh
docker compose exec php bin/console cache:pool:clear cache.rate_limiter
```

Faire une sauvegarde (utile pour l'étape 6, variante B) :

```zsh
scripts/sauvegarde.sh
```

Retrouver l'identifiant de l'objet de démonstration. **À relancer dans chaque nouveau terminal et après chaque chargement du jeu d'essai** (les identifiants changent) :

```zsh
ID=$(docker compose exec -T database psql -U pretoutil -d pretoutil -tAc "SELECT id FROM objet WHERE nom = 'Perceuse-visseuse 18 V'")
echo $ID
```

> `$ID` se lit, il ne s'écrit pas : `$10722` serait lu par zsh comme `$1` suivi de `0722`. Pour un identifiant écrit en dur, pas de `$`.

À ouvrir à l'avance :

- **Navigateur** : <https://localhost> (certificat accepté), un onglet privé pour le deuxième compte.
- **Terminal** : deux fenêtres (une pour les commandes, une pour les journaux PostgreSQL de l'étape 3).

Comptes de test, mot de passe `PretOutil-Test-2026` :

| Compte | Utilisé à l'étape |
| --- | --- |
| `adherent@pretoutil.test` | 1 et 2 (réserver) |
| `gestionnaire@pretoutil.test` | 7 (deux onglets) |

---

## 1. Maquette, puis écran réel

Maquette de l'écran E4 (fiche et réservation), puis l'écran réel, connecté en `adherent@pretoutil.test` :

```zsh
open docs/maquettes/e4-detail-reservation.png
```

```zsh
open "https://localhost/catalogue/$ID"
```

Montrer les éléments communs : titre et caractéristiques de l'objet, panneau « Réserver cet objet » avec les deux dates, périodes déjà réservées.

Enchaînement des écrans, si question :

```zsh
open docs/diagrammes/enchainement-ecrans.svg
```

Autres paires, si le jury en demande une autre :

```zsh
open docs/maquettes/e3-catalogue.png "https://localhost/catalogue"
```

```zsh
open docs/maquettes/e5-mes-reservations.png "https://localhost/mes-reservations"
```

```zsh
open docs/maquettes/e6-sorties-retours.png "https://localhost/gestion/sorties-retours"
```

```zsh
open docs/maquettes/e1-connexion.png "https://localhost/connexion"
```

```zsh
open docs/maquettes/e9-journal-audit.png "https://localhost/admin/journal"
```

**À dire** : « La maquette a servi de cahier des charges visuel ; le gabarit Twig la reprend, avec les composants communs de la charte. »

---

## 2. Une action, couche par couche, jusqu'à la base

**Action** : sur la fiche de la perceuse, réserver de J+3 à J+5. Résultat : redirection vers « Mes réservations » avec « Réservation confirmée ».

Support visuel du trajet :

```zsh
open docs/diagrammes/sequence-reserver.svg docs/diagrammes/architecture.svg
```

| # | Couche | Fichier | À quoi elle sert |
| --- | --- | --- | --- |
| 1 | Présentation (vue) | [templates/catalogue/objet.html.twig](../templates/catalogue/objet.html.twig) | Affiche la fiche et le formulaire ; Twig échappe les données (XSS) |
| 2 | Sécurité d'accès | [config/packages/security.yaml:53-56](../config/packages/security.yaml#L53-L56) et `#[IsGranted('ROLE_USER')]` dans le contrôleur | Seul un adhérent connecté peut réserver |
| 3 | Contrôleur | [src/Controller/CatalogueController.php:67-100](../src/Controller/CatalogueController.php#L67-L100) | Reçoit le POST, vérifie le jeton CSRF via le formulaire, délègue au service, choisit la réponse (303 si succès, 422 si refus). Aucune règle métier |
| 4 | Formulaire et DTO | [src/Form/ReservationType.php](../src/Form/ReservationType.php), [src/Dto/ReservationDto.php:17-23](../src/Dto/ReservationDto.php#L17-L23) | Transporte et valide la saisie (dates présentes, fin après début, pas dans le passé) |
| 5 | Service métier | [src/Service/ReservationService.php:58-105](../src/Service/ReservationService.php#L58-L105) | Applique RG1 à RG5 dans une transaction, verrouille l'adhérent (quota), traduit un conflit SQL en refus métier, journalise après le `COMMIT` |
| 6 | Accès aux données (SQL) | [src/Repository/ReservationRepository.php:270-285](../src/Repository/ReservationRepository.php#L270-L285) | Requêtes Doctrine paramétrées (chevauchement, quota) |
| 7 | Entité | [src/Entity/Reservation.php](../src/Entity/Reservation.php) | Correspondance objet PHP ↔ table `reservation` |
| 8 | Base PostgreSQL | `\d reservation` (étape 5) | Garantit l'intégrité en dernier recours (`CHECK`, `EXCLUDE`, déclencheur) |
| 9 | Accès aux données (NoSQL) | [src/Service/AuditLogger.php:36-50](../src/Service/AuditLogger.php#L36-L50) | Écrit l'action dans MongoDB (`audit_log`, RG8) |

Ouvrir les fichiers dans l'ordre du trajet, un bloc par couche :

```zsh
code -g templates/catalogue/objet.html.twig
```

```zsh
code -g config/packages/security.yaml:53
```

```zsh
code -g src/Controller/CatalogueController.php:67
```

```zsh
code -g src/Form/ReservationType.php src/Dto/ReservationDto.php:17
```

```zsh
code -g src/Service/ReservationService.php:58
```

```zsh
code -g src/Repository/ReservationRepository.php:270
```

```zsh
code -g src/Entity/Reservation.php
```

```zsh
code -g src/Service/AuditLogger.php:36
```

Preuve en base PostgreSQL, juste après l'action :

```zsh
docker compose exec database psql -U pretoutil -d pretoutil -c "SELECT r.id, o.nom, r.date_debut, r.date_fin, r.statut FROM reservation r JOIN objet o ON o.id = r.objet_id ORDER BY r.id DESC LIMIT 1"
```

Attendu : une ligne « Perceuse-visseuse 18 V », statut `confirmee`.

Preuve dans le journal d'audit MongoDB :

```zsh
docker compose exec mongodb sh -c 'mongosh --quiet -u "$MONGO_INITDB_ROOT_USERNAME" -p "$MONGO_INITDB_ROOT_PASSWORD" --authenticationDatabase admin "$MONGO_INITDB_DATABASE" --eval "db.audit_log.find().sort({_id: -1}).limit(1)"'
```

Attendu : un document `action: 'RESERVATION_CREEE'`, acteur `adherent@pretoutil.test`, objet et dates dans `details`.

**À dire** : « Chaque couche a un seul rôle et ne parle qu'à la couche du dessous : le contrôleur ne connaît aucune règle, le service ne connaît pas le HTML, seul le repository parle à la base. »

---

## 3. La requête SQL paramétrée

**Dans le code** : `existeChevauchement()`. Montrer les marqueurs `:objet`, `:debut`, `:fin` et les `setParameter()` : aucune valeur n'est concaténée dans la requête.

```zsh
code -g src/Repository/ReservationRepository.php:270
```

**En direct, côté PostgreSQL** (optionnel, mais très parlant) : on demande temporairement à PostgreSQL d'écrire chaque requête reçue.

Terminal 1, activer le journal des requêtes :

```zsh
docker compose exec database psql -U pretoutil -d pretoutil -c "ALTER SYSTEM SET log_statement = 'all'" -c "SELECT pg_reload_conf()"
```

Terminal 2, suivre le journal en filtrant la requête de chevauchement :

```zsh
docker compose logs -f --since 1s database | grep -A1 "date_debut <="
```

Terminal 1, déclencher la requête :

```zsh
curl -sk "https://localhost/api/objets/$ID/disponibilites?debut=2026-12-20&fin=2026-12-21"
```

Attendu dans le terminal 2 :

```text
LOG:  execute <unnamed>: SELECT 1 AS sclr_0 FROM reservation r0_ WHERE r0_.objet_id = $1 AND r0_.statut IN ($2, $3) AND r0_.date_debut <= $4 AND r0_.date_fin >= $5 LIMIT 1
DETAIL:  parameters: $1 = '...', $2 = 'confirmee', $3 = 'en_cours', $4 = '2026-12-21', $5 = '2026-12-20'
```

**Toujours remettre le réglage d'origine ensuite** : `Ctrl+C` dans le terminal 2, puis dans le terminal 1 :

```zsh
docker compose exec database psql -U pretoutil -d pretoutil -c "ALTER SYSTEM RESET log_statement" -c "SELECT pg_reload_conf()"
```

**À dire** : « La requête part avec des marqueurs `$1` à `$5`, les valeurs voyagent à part : une saisie ne peut jamais devenir du SQL. »

---

## 4. Donnée invalide, puis injection SQL, sans l'interface

`-w " %{http_code}\n"` affiche le code HTTP, que `-s` masque.

**4a. Donnée invalide** (le 30 février n'existe pas) :

```zsh
curl -sk -w " %{http_code}\n" "https://localhost/api/objets/$ID/disponibilites?debut=2026-02-30&fin=2026-03-02"
```

Attendu : `{"erreur":"Le paramètre debut doit être une date au format AAAA-MM-JJ."} 400`

**4b. Injection SQL** (`2026-12-10' OR '1'='1`, encodé dans l'URL) :

```zsh
curl -sk -w " %{http_code}\n" "https://localhost/api/objets/$ID/disponibilites?debut=2026-12-10%27%20OR%20%271%27=%271&fin=2026-12-12"
```

Attendu : le même message, code `400`, aucun `SQLSTATE` dans la réponse.

Code qui refuse : la lecture des dates (format exact exigé), puis la mise en forme des erreurs (toujours en JSON générique, sans détail technique) :

```zsh
code -g src/Controller/Api/DisponibiliteController.php:87
```

```zsh
code -g src/EventSubscriber/ApiExceptionSubscriber.php
```

**4c. Directement en base, avec le compte de l'application** (on contourne toute l'application) :

```zsh
docker compose exec php bin/console dbal:run-sql "UPDATE reservation SET date_fin = date_debut - 1 WHERE id = (SELECT min(id) FROM reservation)"
```

Attendu : `violates check constraint "ck_reservation_dates"`. Rien n'est modifié. Le message complet est normal ici : c'est la console du serveur, pas une réponse envoyée à un utilisateur.

```zsh
docker compose exec php bin/console dbal:run-sql "DELETE FROM reservation"
```

Attendu : `permission denied for table reservation`. Le compte `pretoutil_app` n'a pas le droit de supprimer :

```zsh
code -g migrations/Version20261123140000.php:39
```

> Si `$ID` est vide ou faux, l'API répond `{"erreur":"Objet introuvable."}` : l'objet est chargé avant la lecture des dates. Relancer la commande `ID=...` de la préparation.

**À dire** : « Le navigateur ne protège rien : JavaScript et attributs HTML se contournent. Trois défenses côté serveur : la validation du format, les requêtes paramétrées, et la base elle-même. »

---

## 5. Schéma de la base et ses contraintes

MPD :

```zsh
open docs/conception/mpd.png
```

Script SQL du MPD :

```zsh
code -g docs/conception/mpd.sql
```

Contraintes `CHECK` et `EXCLUDE` (ligne 32 : email en minuscules, ligne 39 : `ck_reservation_dates`, ligne 49 : `EXCLUDE`) :

```zsh
code -g migrations/Version20261123095233.php:32
```

Déclencheur des transitions de statut :

```zsh
code -g migrations/Version20261207100000.php:29
```

Dans la base, en direct :

```zsh
docker compose exec database psql -U pretoutil -d pretoutil -c '\d reservation'
```

```zsh
docker compose exec database psql -U pretoutil -d pretoutil -c '\d utilisateur'
```

À pointer dans la sortie :

| Demande du jury | Où le voir |
| --- | --- |
| Clé primaire | `"reservation_pkey" PRIMARY KEY, btree (id)` |
| Clés étrangères | bloc `Foreign-key constraints`, toutes `ON DELETE RESTRICT` |
| Unicité | dans `\d utilisateur` : index `UNIQUE` sur `email` |
| Valeurs obligatoires | colonne `Nullable` : `not null` sur `date_debut`, `date_fin`, `statut`... |
| Règles de valeurs | bloc `Check constraints` (`ck_reservation_dates`, celle de l'étape 4c) |
| Pas de chevauchement (RG2) | `ex_reservation_chevauchement EXCLUDE USING gist` dans `Indexes` |
| Transitions de statut | bloc `Triggers` |

`\d reservation` montre 7 `CHECK` et 4 clés étrangères : les 3 autres `CHECK` sont sur `objet` et `utilisateur`, la 5e clé étrangère est `objet.categorie_id`.

**À dire** : « Ce que la base peut garantir, elle le garantit, quel que soit le code qui écrit. »

---

## 6. Restaurer la base de test avec son jeu d'essai

**Variante A, le jeu d'essai** (recommandée, 5 secondes) :

```zsh
docker compose exec php bin/console doctrine:fixtures:load --no-interaction --em=proprietaire
```

`--em=proprietaire` : le chargement vide les tables, ce que le compte de l'application n'a pas le droit de faire.

Fichiers à montrer (6 catégories, 5 comptes, 24 objets, 11 réservations, une par cas à tester) :

```zsh
code -g src/DataFixtures/JeuDEssaiFixtures.php src/Demo/JeuDEssai.php
```

Vérification :

```zsh
docker compose exec database psql -U pretoutil -d pretoutil -c "SELECT statut, count(*) FROM reservation GROUP BY statut ORDER BY statut"
```

La réservation de l'étape 2 a disparu, chaque statut est représenté.

**Variante B, depuis une sauvegarde** (si le jury parle de sauvegarde). La commande prend la sauvegarde la plus récente de `sauvegardes/` :

```zsh
scripts/restauration.sh "sauvegardes/$(ls -t sauvegardes | head -1)"
```

Répondre `o` à la confirmation. Le script vérifie les empreintes SHA-256, puis restaure PostgreSQL dans une seule transaction (en cas d'erreur, rien ne change) et MongoDB.

```zsh
code -g scripts/restauration.sh
```

Après l'une ou l'autre, **recalculer l'identifiant** (il a changé) :

```zsh
ID=$(docker compose exec -T database psql -U pretoutil -d pretoutil -tAc "SELECT id FROM objet WHERE nom = 'Perceuse-visseuse 18 V'")
echo $ID
```

**À dire** : « On repart toujours du même état connu : les tests et la démonstration sont reproductibles. »

---

## 7. La même donnée modifiée dans deux onglets

**Scénario** : deux gestionnaires valident la même sortie en même temps.

1. Se connecter en `gestionnaire@pretoutil.test`.
2. Ouvrir l'écran E6 dans **deux onglets** (bloc ci-dessous). La liste « À sortir aujourd'hui » contient une réservation du jeu d'essai.
3. Onglet 1 : « Valider la sortie ». Attendu : « Sortie validée : ... remis à ... ».
4. Onglet 2, **sans recharger** : « Valider la sortie » sur la même ligne. Attendu : « Cette sortie ne peut pas être validée : la réservation n'est plus confirmée. »

```zsh
open "https://localhost/gestion/sorties-retours" && open "https://localhost/gestion/sorties-retours"
```

Code à montrer : `validerSortie()` (transaction, verrou, puis relecture du statut avant d'agir), `verrouiller()` (`SELECT ... FOR UPDATE`), et le contrôleur qui transforme le refus en message, sans erreur 500 :

```zsh
code -g src/Service/ReservationService.php:156
```

```zsh
code -g src/Repository/ReservationRepository.php:167
```

```zsh
code -g src/Controller/SortiesRetoursController.php:49
```

Le même principe protège la réservation : `reserver()` verrouille l'adhérent (quota RG4, ligne 72), et si deux réservations du même objet arrivent en même temps, la contrainte `EXCLUDE` refuse la seconde, traduite en message par `traduireConflit()` (ligne 301) :

```zsh
code -g src/Service/ReservationService.php:301
```

Vérification en base, une seule sortie enregistrée :

```zsh
docker compose exec database psql -U pretoutil -d pretoutil -c "SELECT id, statut, sortie_le FROM reservation WHERE statut = 'en_cours' ORDER BY sortie_le DESC NULLS LAST LIMIT 1"
```

**À dire** : « Le second onglet affiche une page périmée. Le serveur ne lui fait pas confiance : il verrouille la ligne, relit son statut réel, et refuse proprement. »

---

## 8. Lancer les tests

Suite complète (environ 45 secondes) :

```zsh
docker compose exec php bin/phpunit
```

Attendu : `OK (486 tests, 2171 assertions)`.

> Une ligne `[error] Uncaught PHP Exception ... NotFoundHttpException` peut s'afficher pendant l'exécution : c'est un test qui vérifie volontairement une erreur 404. Seule la dernière ligne compte.

Par catégorie, avec les noms des tests lisibles (`--testdox`).

Tests unitaires (règles métier, base simulée), attendu `OK (54 tests, 250 assertions)` :

```zsh
docker compose exec php bin/phpunit --testdox tests/Service
```

Droits (Voters), attendu `OK (31 tests, 31 assertions)` :

```zsh
docker compose exec php bin/phpunit --testdox tests/Security
```

Sécurité (CSRF, injection SQL et NoSQL, XSS, blocage de connexion), attendu `OK (59 tests, 208 assertions)` :

```zsh
docker compose exec php bin/phpunit --testdox tests/Controller/SecuriteTest.php
```

Fichiers à ouvrir si le jury veut voir un test, et la correspondance règles ↔ tests :

```zsh
code -g tests/Controller/SecuriteTest.php tests/Service/ReservationServiceTest.php
```

```zsh
code -g docs/tests/correspondance-rg-tests.md
```

**À dire** : « Les tests d'intégration tournent sur une base à part, `pretoutil_test`, dans une transaction annulée à la fin : ils ne touchent pas aux données de démonstration. »
