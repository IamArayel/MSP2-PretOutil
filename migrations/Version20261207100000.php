<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Cycle de vie de la réservation : seules les transitions du cahier des charges sont acceptées.
 *
 * Confirmée -> En cours (sortie) ou Annulée ; En cours -> Terminée (retour). Annulée et Terminée
 * sont des états finaux. Une contrainte CHECK ne voit que la nouvelle ligne : seul un déclencheur
 * compare l'ancien statut (OLD) et le nouveau (NEW). Recopié de docs/conception/mpd.sql.
 *
 * Doctrine ne lit ni les fonctions ni les déclencheurs : aucune migration générée ne les supprimera.
 */
final class Version20261207100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Déclencheur tg_reservation_transition_statut (transitions de statut autorisées)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE FUNCTION fn_reservation_transition_statut() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NOT (
                       (OLD.statut = 'confirmee' AND NEW.statut IN ('en_cours', 'annulee'))
                    OR (OLD.statut = 'en_cours' AND NEW.statut = 'terminee')
                ) THEN
                    RAISE EXCEPTION 'Transition de statut interdite : % vers %', OLD.statut, NEW.statut
                        USING ERRCODE = 'check_violation', CONSTRAINT = 'tg_reservation_transition_statut';
                END IF;

                RETURN NEW;
            END;
            $$
            SQL);

        // Déclenché seulement quand le statut change : une mise à jour qui garde le statut passe.
        $this->addSql(<<<'SQL'
            CREATE TRIGGER tg_reservation_transition_statut
                BEFORE UPDATE OF statut ON reservation
                FOR EACH ROW
                WHEN (OLD.statut IS DISTINCT FROM NEW.statut)
                EXECUTE FUNCTION fn_reservation_transition_statut()
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TRIGGER IF EXISTS tg_reservation_transition_statut ON reservation');
        $this->addSql('DROP FUNCTION IF EXISTS fn_reservation_transition_statut()');
    }
}
