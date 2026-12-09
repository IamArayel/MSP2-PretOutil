#!/usr/bin/env bash
# Prêt'Outil : actions de la démonstration du rattrapage (voir presentation/demo-rattrapage.md).
#
# Usage : presentation/demo.sh <action>      (presentation/demo.sh sans argument liste les actions)
#
# Chaque action affiche la commande qu'elle lance, pour que le jury la voie.
# L'identifiant de l'objet de démonstration est recalculé à chaque appel.
set -uo pipefail

cd "$(dirname "$0")/.."

readonly OBJET_DEMO="Perceuse-visseuse 18 V"
readonly SERVICE="src/Service/ReservationService.php"
readonly TEST_RG3="docker compose exec php bin/phpunit --testdox --filter testRG3Duree tests/Service/ReservationServiceTest.php"

titre() { printf '\n\033[1;34m== %s\033[0m\n' "$1"; }

# Affiche la commande, puis l'exécute.
lancer() {
    printf '\033[2m$ %s\033[0m\n' "$1"
    eval "$1"
}

id_objet() {
    local id
    id=$(docker compose exec -T database psql -U pretoutil -d pretoutil -tAc "SELECT id FROM objet WHERE nom = '$OBJET_DEMO'")
    [ -n "$id" ] || { echo "Objet « $OBJET_DEMO » introuvable : charger le jeu d'essai (action jeu-essai)." >&2; exit 1; }
    echo "$id"
}

psql_cmd() { echo "docker compose exec database psql -U pretoutil -d pretoutil -c \"$1\""; }

preparer() {
    titre "Démarrage de la pile"
    lancer "docker compose up -d --wait"
    jeu_essai
    titre "Déblocage des comptes"
    lancer "docker compose exec php bin/console cache:pool:clear cache.rate_limiter"
}

jeu_essai() {
    titre "Chargement du jeu d'essai"
    lancer "docker compose exec php bin/console doctrine:fixtures:load --no-interaction --em=proprietaire"
    lancer "$(psql_cmd "SELECT statut, count(*) FROM reservation GROUP BY statut ORDER BY statut")"
    echo "Objet de démonstration : $OBJET_DEMO, id $(id_objet)"
}

maquette_e4() {
    local id
    id=$(id_objet)
    lancer "open docs/maquettes/e4-detail-reservation.png"
    lancer "open https://localhost/catalogue/$id"
}

preuve_reservation() {
    titre "Dernière réservation (PostgreSQL)"
    lancer "$(psql_cmd "SELECT r.id, o.nom, r.date_debut, r.date_fin, r.statut FROM reservation r JOIN objet o ON o.id = r.objet_id ORDER BY r.id DESC LIMIT 1")"
    titre "Dernière entrée du journal d'audit (MongoDB)"
    lancer "docker compose exec mongodb sh -c 'mongosh --quiet -u \"\$MONGO_INITDB_ROOT_USERNAME\" -p \"\$MONGO_INITDB_ROOT_PASSWORD\" --authenticationDatabase admin \"\$MONGO_INITDB_DATABASE\" --eval \"db.audit_log.find().sort({_id: -1}).limit(1)\"'"
}

journal_sql_on() {
    titre "Journal des requêtes PostgreSQL activé (penser à journal-sql-off)"
    lancer "$(psql_cmd "ALTER SYSTEM SET log_statement = 'all'") -c \"SELECT pg_reload_conf()\""
}

journal_sql_suivre() {
    titre "Requête de chevauchement telle que PostgreSQL la reçoit (Ctrl+C pour arrêter)"
    lancer "docker compose logs -f --since 1s database | grep -A1 'date_fin >= \\\$5 ORDER BY'"
}

journal_sql_declencher() {
    local id
    id=$(id_objet)
    titre "Appel de l'API (la requête apparaît dans le terminal de journal-sql-suivre)"
    lancer "curl -sk -w ' %{http_code}\n' 'https://localhost/api/objets/$id/disponibilites?debut=2026-12-20&fin=2026-12-21'"
}

journal_sql_off() {
    titre "Journal des requêtes PostgreSQL désactivé"
    lancer "$(psql_cmd "ALTER SYSTEM RESET log_statement") -c \"SELECT pg_reload_conf()\""
}

api_invalide() {
    local id
    id=$(id_objet)
    titre "4a. Donnée invalide : le 30 février (attendu : 400)"
    lancer "curl -sk -w ' %{http_code}\n' 'https://localhost/api/objets/$id/disponibilites?debut=2026-02-30&fin=2026-03-02'"
}

api_injection() {
    local id
    id=$(id_objet)
    titre "4b. Injection SQL : 2026-12-10' OR '1'='1 (attendu : 400, aucun SQLSTATE)"
    lancer "curl -sk -w ' %{http_code}\n' 'https://localhost/api/objets/$id/disponibilites?debut=2026-12-10%27%20OR%20%271%27=%271&fin=2026-12-12'"
}

base_check() {
    titre "4c. Date de fin avant la date de début, compte de l'application (attendu : ck_reservation_dates)"
    lancer "docker compose exec php bin/console dbal:run-sql \"UPDATE reservation SET date_fin = date_debut - 1 WHERE id = (SELECT min(id) FROM reservation)\" 2>&1 | grep -m1 -o 'violates check constraint \"[a-z_]*\"'"
}

base_delete() {
    titre "4c. Suppression, compte de l'application (attendu : permission denied)"
    lancer "docker compose exec php bin/console dbal:run-sql \"DELETE FROM reservation\" 2>&1 | grep -m1 -o 'permission denied for table [a-z_]*'"
}

tables() {
    titre "Tables de la base"
    lancer "$(psql_cmd '\dt')"
    titre "Nombre de lignes par table"
    lancer "$(psql_cmd "SELECT 'categorie' AS table_, count(*) FROM categorie UNION ALL SELECT 'utilisateur', count(*) FROM utilisateur UNION ALL SELECT 'objet', count(*) FROM objet UNION ALL SELECT 'reservation', count(*) FROM reservation")"
}

schema() {
    titre "Structure et contraintes de reservation"
    lancer "$(psql_cmd '\d reservation')"
    titre "Structure et contraintes d'utilisateur"
    lancer "$(psql_cmd '\d utilisateur')"
}

session_psql() {
    titre "Session psql (\\q pour quitter)"
    lancer "docker compose exec database psql -U pretoutil -d pretoutil"
}

deux_onglets() {
    titre "Écran E6 dans deux onglets (connecté en gestionnaire@pretoutil.test)"
    lancer "open https://localhost/gestion/sorties-retours && open https://localhost/gestion/sorties-retours"
}

derniere_sortie() {
    titre "Dernière sortie enregistrée"
    lancer "$(psql_cmd "SELECT id, statut, sortie_le FROM reservation WHERE statut = 'en_cours' ORDER BY sortie_le DESC NULLS LAST LIMIT 1")"
}

tests_tous() {
    titre "Suite complète (environ 45 secondes)"
    lancer "docker compose exec php bin/phpunit"
}

tests_unitaires() {
    titre "Tests unitaires (règles métier) et droits (Voters)"
    lancer "docker compose exec php bin/phpunit --testdox tests/Service"
    lancer "docker compose exec php bin/phpunit --testdox tests/Security"
}

tests_securite() {
    titre "Tests de sécurité (CSRF, injections SQL et NoSQL, XSS, blocage de connexion)"
    lancer "docker compose exec php bin/phpunit --testdox tests/Controller/SecuriteTest.php"
}

casser_rg3() {
    if ! git diff --quiet -- "$SERVICE"; then
        echo "$SERVICE est déjà modifié : rien n'est fait (lancer d'abord reparer-rg3)." >&2
        exit 1
    fi
    titre "Bug volontaire : durée maximale 14 -> 15 jours"
    lancer "sed -i '' 's/DUREE_MAX_JOURS = 14;/DUREE_MAX_JOURS = 15;/' $SERVICE"
    lancer "git diff $SERVICE"
    titre "Test RG3 (attendu : FAILURES!)"
    lancer "$TEST_RG3"
}

reparer_rg3() {
    titre "Correction : durée maximale 15 -> 14 jours"
    lancer "sed -i '' 's/DUREE_MAX_JOURS = 15;/DUREE_MAX_JOURS = 14;/' $SERVICE"
    if git diff --quiet -- "$SERVICE"; then
        echo "$SERVICE est revenu à son état d'origine."
    else
        echo "Attention : $SERVICE diffère encore du dernier commit." >&2
    fi
    titre "Test RG3 (attendu : OK)"
    lancer "$TEST_RG3"
}

usage() {
    cat <<'TXT'
Usage : presentation/demo.sh <action>

  preparer               démarrer la pile, charger le jeu d'essai, débloquer les comptes
  jeu-essai              charger le jeu d'essai (étape 6)
  maquette-e4            ouvrir la maquette E4 et l'écran réel (étape 1)
  preuve-reservation     dernière réservation et dernière entrée d'audit (étape 2)
  journal-sql-on         activer le journal des requêtes PostgreSQL (étape 3)
  journal-sql-suivre     suivre la requête paramétrée (étape 3, second terminal)
  journal-sql-declencher appeler l'API pour déclencher la requête (étape 3)
  journal-sql-off        désactiver le journal des requêtes (étape 3)
  api-invalide           4a, donnée invalide
  api-injection          4b, injection SQL
  base-check             4c, contrainte CHECK
  base-delete            4c, DELETE refusé
  tables                 tables et nombre de lignes (étape 5)
  schema                 \d reservation et \d utilisateur (étape 5)
  psql                   session psql (étape 5)
  deux-onglets           écran E6 dans deux onglets (étape 7)
  derniere-sortie        dernière sortie enregistrée (étape 7)
  tests                  suite complète (étape 8)
  tests-unitaires        tests unitaires et Voters (étape 8)
  tests-securite         tests de sécurité (étape 8)
  casser-rg3             extra : bug volontaire et test qui échoue
  reparer-rg3            extra : correction et test qui repasse
TXT
}

case "${1:-}" in
    preparer) preparer ;;
    jeu-essai) jeu_essai ;;
    maquette-e4) maquette_e4 ;;
    preuve-reservation) preuve_reservation ;;
    journal-sql-on) journal_sql_on ;;
    journal-sql-suivre) journal_sql_suivre ;;
    journal-sql-declencher) journal_sql_declencher ;;
    journal-sql-off) journal_sql_off ;;
    api-invalide) api_invalide ;;
    api-injection) api_injection ;;
    base-check) base_check ;;
    base-delete) base_delete ;;
    tables) tables ;;
    schema) schema ;;
    psql) session_psql ;;
    deux-onglets) deux_onglets ;;
    derniere-sortie) derniere_sortie ;;
    tests) tests_tous ;;
    tests-unitaires) tests_unitaires ;;
    tests-securite) tests_securite ;;
    casser-rg3) casser_rg3 ;;
    reparer-rg3) reparer_rg3 ;;
    *) usage; exit 1 ;;
esac
