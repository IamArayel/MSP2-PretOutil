# Rattrapage Prêt'Outil : déroulé de la démonstration en direct

Huit étapes, dans l'ordre demandé par le jury. Pour chacune : ce qu'il faut afficher, les commandes à taper, le résultat attendu et la phrase à dire.

Chaque bloc de code se copie et se colle tel quel dans le terminal zsh, depuis la racine du projet : aucune valeur à remplacer, aucun commentaire (zsh les refuse par défaut). Les liens vers les fichiers s'ouvrent dans VS Code avec les bonnes lignes sélectionnées. Commandes testées le 2026-12-08.

Raccourcis : [presentation/demo.sh](demo.sh) regroupe ces actions (`presentation/demo.sh` sans argument les liste). Chacune affiche la commande lancée et recalcule l'identifiant de l'objet de démonstration. Elles sont aussi dans le dossier **MSP2** de l'extension VS Code Commands, numérotées par étape.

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

## 2. Une action, couche par couche, jusqu'à la base de données

**Action** : sur la fiche de la perceuse, réserver de J+4 à J+6 (la perceuse est déjà réservée de J+0 à J+3 et de J+7 à J+10). Résultat : redirection vers « Mes réservations » avec « Réservation confirmée ».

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

[src/Repository/ReservationRepository.php:270-285](../src/Repository/ReservationRepository.php#L270-L285)

**En direct, côté PostgreSQL** (optionnel, mais très parlant) : on demande temporairement à PostgreSQL d'écrire chaque requête reçue.

Terminal 1, activer le journal des requêtes :

```zsh
docker compose exec database psql -U pretoutil -d pretoutil -c "ALTER SYSTEM SET log_statement = 'all'" -c "SELECT pg_reload_conf()"
```

Terminal 2, suivre le journal en filtrant la requête de chevauchement :

```zsh
docker compose logs -f --since 1s database | grep -A1 'date_fin >= \$5 LIMIT'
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

[src/Controller/Api/DisponibiliteController.php:87-97](../src/Controller/Api/DisponibiliteController.php#L87-L97)

[src/EventSubscriber/ApiExceptionSubscriber.php](../src/EventSubscriber/ApiExceptionSubscriber.php)

**4c. Directement en base, avec le compte de l'application** (on contourne toute l'application) :

```zsh
docker compose exec php bin/console dbal:run-sql "UPDATE reservation SET date_fin = date_debut - 1 WHERE id = (SELECT min(id) FROM reservation)"
```

Attendu : `violates check constraint "ck_reservation_dates"`. Rien n'est modifié. Le message complet est normal ici : c'est la console du serveur, pas une réponse envoyée à un utilisateur.

```zsh
docker compose exec php bin/console dbal:run-sql "DELETE FROM reservation"
```

Attendu : `permission denied for table reservation`. Le compte `pretoutil_app` n'a pas le droit de supprimer :

[migrations/Version20261123140000.php:39-44](../migrations/Version20261123140000.php#L39-L44)

> Si `$ID` est vide ou faux, l'API répond `{"erreur":"Objet introuvable."}` : l'objet est chargé avant la lecture des dates. Relancer la commande `ID=...` de la préparation.

**À dire** : « Le navigateur ne protège rien : JavaScript et attributs HTML se contournent. Trois défenses côté serveur : la validation du format, les requêtes paramétrées, et la base elle-même. »

---

## 5. Schéma de la base et ses contraintes

MPD :

```zsh
open docs/conception/mpd.png
```

Script SQL du MPD :

[docs/conception/mpd.sql](../docs/conception/mpd.sql)

Contraintes `CHECK` et `EXCLUDE` :

- [Version20261123095233.php:32](../migrations/Version20261123095233.php#L32) : email en minuscules
- [Version20261123095233.php:39](../migrations/Version20261123095233.php#L39) : `ck_reservation_dates` (celle de l'étape 4c)
- [Version20261123095233.php:49](../migrations/Version20261123095233.php#L49) : `EXCLUDE` (RG2)

Déclencheur des transitions de statut :

[migrations/Version20261207100000.php:29-50](../migrations/Version20261207100000.php#L29-L50)

### Se connecter à la base

Ouvrir une session `psql` dans le conteneur PostgreSQL, avec le compte propriétaire du schéma (aucun mot de passe demandé : connexion locale au conteneur) :

```zsh
docker compose exec database psql -U pretoutil -d pretoutil
```

L'invite devient `pretoutil=#`. Les commandes ci-dessous se collent à cette invite, une par une. Pour quitter :

```sql
\q
```

Variante, avec le compte de l'application (droits minimaux, invite `pretoutil=>`) :

```zsh
docker compose exec database psql -U pretoutil_app -d pretoutil
```

### Lister les tables

```sql
\dt
```

Attendu : `categorie`, `objet`, `reservation`, `utilisateur`, plus `doctrine_migration_versions`, la table technique où Doctrine note les migrations déjà appliquées (elle ne fait pas partie du MPD).

### Afficher le contenu de chaque table

Pour que les lignes longues restent lisibles (affichage en colonnes si ça tient, sinon une fiche par ligne) :

```sql
\x auto
```

```sql
SELECT * FROM categorie ORDER BY id;
```

```sql
SELECT * FROM utilisateur ORDER BY id;
```

```sql
SELECT * FROM objet ORDER BY id;
```

```sql
SELECT * FROM reservation ORDER BY id;
```

Attendu avec le jeu d'essai : 6 catégories, 5 comptes, 24 objets, 13 réservations. Si l'affichage remplit l'écran, `q` rend la main.

À pointer dans `utilisateur` : la colonne `mot_de_passe` ne contient que des empreintes bcrypt (`$2y$13$...`), jamais de mot de passe en clair.

Les mêmes commandes, sans ouvrir de session (depuis le terminal zsh) :

```zsh
docker compose exec database psql -U pretoutil -d pretoutil -c '\dt'
```

```zsh
docker compose exec database psql -U pretoutil -d pretoutil -c 'SELECT * FROM categorie ORDER BY id'
```

```zsh
docker compose exec database psql -U pretoutil -d pretoutil -c 'SELECT * FROM utilisateur ORDER BY id'
```

```zsh
docker compose exec database psql -U pretoutil -d pretoutil -c 'SELECT * FROM objet ORDER BY id'
```

```zsh
docker compose exec database psql -U pretoutil -d pretoutil -c 'SELECT * FROM reservation ORDER BY id'
```

### Structure et contraintes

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

Fichiers à montrer (6 catégories, 5 comptes, 24 objets, 13 réservations, une par cas à tester) :

- [src/DataFixtures/JeuDEssaiFixtures.php](../src/DataFixtures/JeuDEssaiFixtures.php)
- [src/Demo/JeuDEssai.php](../src/Demo/JeuDEssai.php)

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

[scripts/restauration.sh](../scripts/restauration.sh)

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

Code à montrer :

- [ReservationService.php:156-188](../src/Service/ReservationService.php#L156-L188) : `validerSortie()`, transaction, verrou, puis relecture du statut avant d'agir
- [ReservationRepository.php:167-175](../src/Repository/ReservationRepository.php#L167-L175) : `verrouiller()`, `SELECT ... FOR UPDATE` (`LockMode::PESSIMISTIC_WRITE`)
- [SortiesRetoursController.php:49-65](../src/Controller/SortiesRetoursController.php#L49-L65) : transforme le refus en message, sans erreur 500

Le même principe protège la réservation :

- [ReservationService.php:72-76](../src/Service/ReservationService.php#L72-L76) : `reserver()` verrouille l'adhérent (quota RG4)
- [ReservationService.php:301-308](../src/Service/ReservationService.php#L301-L308) : si deux réservations du même objet arrivent en même temps, la contrainte `EXCLUDE` refuse la seconde, traduite en message par `traduireConflit()`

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

- [tests/Controller/SecuriteTest.php](../tests/Controller/SecuriteTest.php)
- [tests/Service/ReservationServiceTest.php](../tests/Service/ReservationServiceTest.php)

[docs/tests/correspondance-rg-tests.md](../docs/tests/correspondance-rg-tests.md)

**À dire** : « Les tests d'intégration tournent sur une base à part, `pretoutil_test`, dans une transaction annulée à la fin : ils ne touchent pas aux données de démonstration. »

---

## Extras

### Un test qui échoue

But : montrer qu'un test détecte une régression. On introduit un bug volontaire dans une règle métier, le test échoue, on corrige, il repasse.

Règle visée : RG3, une réservation dure 14 jours au maximum.

- [ReservationService.php:37](../src/Service/ReservationService.php#L37) : la constante `DUREE_MAX_JOURS = 14`
- [ReservationServiceTest.php:139-160](../tests/Service/ReservationServiceTest.php#L139-L160) : deux cas limites, 14 jours accepté et 15 jours refusé

**1. Le test passe** :

```zsh
docker compose exec php bin/phpunit --testdox --filter testRG3Duree tests/Service/ReservationServiceTest.php
```

Attendu : `OK (2 tests, 6 assertions)`.

**2. Introduire le bug** (la durée maximale passe à 15 jours) :

```zsh
sed -i '' 's/DUREE_MAX_JOURS = 14;/DUREE_MAX_JOURS = 15;/' src/Service/ReservationService.php && git diff src/Service/ReservationService.php
```

Attendu : le diff montre `- ... = 14;` et `+ ... = 15;`.

**3. Relancer le test** :

```zsh
docker compose exec php bin/phpunit --testdox --filter testRG3Duree tests/Service/ReservationServiceTest.php
```

Attendu :

```text
 ✔ R g 3 duree with 14 jours exactement : accepté
 ✘ R g 3 duree with 15 jours : refusé
   ├ Doctrine\DBAL\Connection::beginTransaction(): void was not expected to be called, actually called 1 time.
   │ /app/src/Service/ReservationService.php:69
FAILURES!
Tests: 2, Assertions: 2, Failures: 1.
```

Lecture du message : une demande de 15 jours aurait dû être refusée **avant** d'ouvrir une transaction. Avec le bug, elle passe le contrôle de durée et le service ouvre une transaction (ligne 69) : le test le détecte et nomme le cas qui casse.

**4. Corriger et vérifier** :

```zsh
sed -i '' 's/DUREE_MAX_JOURS = 15;/DUREE_MAX_JOURS = 14;/' src/Service/ReservationService.php && git diff --stat src/Service/ReservationService.php
```

Attendu : aucune sortie (le fichier est revenu à son état d'origine).

```zsh
docker compose exec php bin/phpunit --testdox --filter testRG3Duree tests/Service/ReservationServiceTest.php
```

Attendu : `OK (2 tests, 6 assertions)`.

> Ne pas oublier l'étape 4 : sans elle, le bug reste dans le code. `git diff --stat` vide confirme le retour à l'état d'origine.

**À dire** : « Le test fixe la règle aux deux bornes, 14 et 15 jours. Si quelqu'un change la règle par erreur, la suite échoue avant la mise en production, et la CI bloque la pull request. »
