<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Dto\CriteresCatalogue;
use App\Entity\Categorie;
use App\Entity\Objet;
use App\Enum\EtatObjet;
use App\Enum\StatutReservation;
use App\Pagination\Page;
use App\Repository\ObjetRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Requêtes du catalogue (E3, US3) et de la gestion du catalogue (E7, US6) sur PostgreSQL :
 * recherche sans accents (extension unaccent), filtres, disponibilité et pagination.
 */
final class ObjetRepositoryIntegrationTest extends KernelTestCase
{
    use DonneesDeTestTrait;

    private const string AUJOURDHUI = '2026-12-10';

    private ObjetRepository $repository;
    private Categorie $categorie;

    protected function setUp(): void
    {
        $this->ouvrirTransaction();
        $this->repository = self::getContainer()->get(ObjetRepository::class);
        $this->categorie = $this->categorie('Outillage (test)');
    }

    protected function tearDown(): void
    {
        $this->annulerTransaction();
        parent::tearDown();
    }

    public function testRechercheSansTenirCompteDeLaCasseNiDesAccents(): void
    {
        $this->objet($this->categorie, 'Échelle télescopique');
        $this->objet($this->categorie, 'Perceuse');

        self::assertSame(['Échelle télescopique'], $this->noms($this->catalogue(new CriteresCatalogue(recherche: '  ECHELLE telesc  '))));
    }

    /** Les jokers SQL saisis sont cherchés tels quels : « 10_mm » ne trouve pas « 10 mm ». */
    public function testJokersSqlSaisisCherchesTelsQuels(): void
    {
        $this->objet($this->categorie, 'Clé 10_mm');
        $this->objet($this->categorie, 'Clé 10 mm');
        $this->objet($this->categorie, 'Remise 100%');
        $this->objet($this->categorie, 'Remise 1000');

        self::assertSame(['Clé 10_mm'], $this->noms($this->catalogue(new CriteresCatalogue(recherche: '10_mm'))));
        self::assertSame(['Remise 100%'], $this->noms($this->catalogue(new CriteresCatalogue(recherche: '100%'))));
    }

    /** Une recherche trop longue est tronquée, pas refusée par la base. */
    public function testRechercheTropLongueTronquee(): void
    {
        $this->objet($this->categorie, str_repeat('a', 120));

        self::assertCount(1, $this->catalogue(new CriteresCatalogue(recherche: str_repeat('a', 150)))->elements);
    }

    public function testCatalogueSansObjetDesactiveEtTrieParNom(): void
    {
        $this->objet($this->categorie, 'Scie');
        $this->objet($this->categorie, 'Marteau');
        $this->objet($this->categorie, 'Ponceuse retirée', actif: false);

        self::assertSame(['Marteau', 'Scie'], $this->noms($this->catalogue(new CriteresCatalogue())));
    }

    public function testFiltreParCategorie(): void
    {
        $jardin = $this->categorie('Jardin (test)');
        $this->objet($this->categorie, 'Perceuse');
        $this->objet($jardin, 'Tondeuse');

        self::assertSame(['Tondeuse'], $this->noms($this->catalogue(new CriteresCatalogue(categorie: $jardin))));
    }

    /** RG5 : un objet hors service n'est pas proposé sur une période ; un objet abîmé l'est. */
    public function testDisponibiliteExclutLesObjetsHorsService(): void
    {
        $this->objet($this->categorie, 'Perceuse abîmée', EtatObjet::Abime);
        $this->objet($this->categorie, 'Perceuse hors service', EtatObjet::HorsService);

        self::assertSame(['Perceuse abîmée'], $this->noms($this->catalogue($this->periode('2026-12-14', '2026-12-16'))));
    }

    /** RG2 : bornes incluses, comme la contrainte ex_reservation_chevauchement. */
    public function testDisponibiliteExclutUneReservationActiveQuiChevauche(): void
    {
        $adherent = $this->utilisateur('Adherent');
        $reserve = $this->objet($this->categorie, 'Réservé du 12 au 14');
        $this->reservation($adherent, $reserve, '2026-12-12', '2026-12-14');
        $this->objet($this->categorie, 'Libre');

        self::assertSame(['Libre'], $this->noms($this->catalogue($this->periode('2026-12-14', '2026-12-16'))));
        self::assertSame(['Libre', 'Réservé du 12 au 14'], $this->noms($this->catalogue($this->periode('2026-12-15', '2026-12-16'))));
    }

    public function testDisponibiliteIgnoreLesReservationsAnnuleesEtTerminees(): void
    {
        $adherent = $this->utilisateur('Adherent');
        $annule = $this->objet($this->categorie, 'Annulé');
        $this->reservation($adherent, $annule, '2026-12-12', '2026-12-14', StatutReservation::Annulee);
        $termine = $this->objet($this->categorie, 'Terminé');
        $this->reservation($adherent, $termine, '2026-12-01', '2026-12-05', StatutReservation::Terminee);

        self::assertSame(['Annulé', 'Terminé'], $this->noms($this->catalogue($this->periode('2026-12-01', '2026-12-14'))));
    }

    /** Un objet dont le retour est en retard n'est réservable sur aucune période future. */
    public function testDisponibiliteExclutUnRetourEnRetard(): void
    {
        $adherent = $this->utilisateur('Adherent');
        $enRetard = $this->objet($this->categorie, 'En retard');
        $this->reservation($adherent, $enRetard, '2026-12-01', '2026-12-05', StatutReservation::EnCours);
        $sortiALHeure = $this->objet($this->categorie, 'Sorti à l\'heure');
        $this->reservation($adherent, $sortiALHeure, '2026-12-08', '2026-12-12', StatutReservation::EnCours);

        self::assertSame(['Sorti à l\'heure'], $this->noms($this->catalogue($this->periode('2026-12-20', '2026-12-22'))));
    }

    public function testPagination(): void
    {
        for ($i = 1; $i <= ObjetRepository::OBJETS_PAR_PAGE + 1; ++$i) {
            $this->objet($this->categorie, \sprintf('Objet %02d', $i));
        }

        $premiere = $this->catalogue(new CriteresCatalogue(), 0);
        $seconde = $this->catalogue(new CriteresCatalogue(), 2);

        self::assertSame(1, $premiere->numero, 'Un numéro de page invalide ramène à la première');
        self::assertSame(21, $premiere->total);
        self::assertCount(20, $premiere->elements);
        self::assertSame(['Objet 21'], $this->noms($seconde));
    }

    /** E7 : objets désactivés compris, après les actifs, avec la même recherche par nom. */
    public function testListerPourGestionActifsPuisDesactives(): void
    {
        $this->objet($this->categorie, 'Ancienne perceuse', actif: false);
        $this->objet($this->categorie, 'Perceuse');
        $this->objet($this->categorie, 'Ponceuse');

        self::assertSame(['Perceuse', 'Ponceuse', 'Ancienne perceuse'], $this->noms($this->repository->listerPourGestion()));
        self::assertSame(['Perceuse', 'Ancienne perceuse'], $this->noms($this->repository->listerPourGestion(1, 'PERCEUSE')));
    }

    /** @return Page<Objet> */
    private function catalogue(CriteresCatalogue $criteres, int $page = 1): Page
    {
        return $this->repository->rechercherCatalogue($criteres, $this->jour(self::AUJOURDHUI), $page);
    }

    private function periode(string $debut, string $fin): CriteresCatalogue
    {
        return new CriteresCatalogue(debut: $this->jour($debut), fin: $this->jour($fin));
    }

    /**
     * @param Page<Objet> $page
     *
     * @return list<string>
     */
    private function noms(Page $page): array
    {
        return array_map(static fn (Objet $objet): string => $objet->getNom(), $page->elements);
    }
}
