<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Utilisateur;
use App\Repository\UtilisateurRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Requêtes sur les comptes : unicité de l'email à l'inscription (E2, US1), noms des acteurs
 * du journal d'audit (E9, US10) et liste des comptes (E8, US9).
 */
final class UtilisateurRepositoryIntegrationTest extends KernelTestCase
{
    use DonneesDeTestTrait;

    private UtilisateurRepository $repository;

    protected function setUp(): void
    {
        $this->ouvrirTransaction();
        $this->repository = self::getContainer()->get(UtilisateurRepository::class);
    }

    protected function tearDown(): void
    {
        $this->annulerTransaction();
        parent::tearDown();
    }

    public function testEmailExisteSansTenirCompteDeLaCasseNiDesEspaces(): void
    {
        $this->utilisateur('Durand', 'Alice');

        self::assertTrue($this->repository->emailExiste('  ALICE.Durand@Integration.test '));
        self::assertFalse($this->repository->emailExiste('bob.durand@integration.test'));
    }

    public function testNomsParIdentifiantEnUneSeuleRequete(): void
    {
        $alice = $this->utilisateur('Durand', 'Alice');
        $bob = $this->utilisateur('Martin', 'Bob');

        $noms = $this->repository->nomsParIdentifiant([$alice->getId(), $bob->getId(), $alice->getId(), 999999999]);

        self::assertSame([$alice->getId() => 'Alice Durand', $bob->getId() => 'Bob Martin'], $this->trier($noms));
    }

    /** Un journal sans acteur connu ne lance aucune requête (IN () serait invalide en SQL). */
    public function testNomsParIdentifiantSansIdentifiant(): void
    {
        self::assertSame([], $this->repository->nomsParIdentifiant([]));
    }

    public function testListerPourGestionActifsPuisDesactivesParNomEtPrenom(): void
    {
        $this->utilisateur('Martin', 'Bob');
        $this->utilisateur('Durand', 'Chloé');
        $this->utilisateur('Durand', 'Alice');
        $this->utilisateur('Abel', 'Zoé', actif: false);

        $noms = array_map(
            static fn (Utilisateur $u): string => $u->getPrenom().' '.$u->getNom(),
            $this->repository->listerPourGestion()->elements,
        );

        self::assertSame(['Alice Durand', 'Chloé Durand', 'Bob Martin', 'Zoé Abel'], $noms);
    }

    public function testListerPourGestionPagine(): void
    {
        for ($i = 1; $i <= UtilisateurRepository::COMPTES_PAR_PAGE + 1; ++$i) {
            $this->utilisateur(\sprintf('Nom%02d', $i));
        }

        $seconde = $this->repository->listerPourGestion(2);

        self::assertSame(21, $seconde->total);
        self::assertSame(['Nom21'], array_map(static fn (Utilisateur $u): string => $u->getNom(), $seconde->elements));
        self::assertSame(1, $this->repository->listerPourGestion(-3)->numero);
    }

    /**
     * @param array<int, string> $noms
     *
     * @return array<int, string>
     */
    private function trier(array $noms): array
    {
        ksort($noms);

        return $noms;
    }
}
