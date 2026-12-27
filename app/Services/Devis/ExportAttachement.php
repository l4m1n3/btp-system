<?php

namespace App\Services\Devis;

use App\Models\Attachement;
use App\Models\Chantier;
use App\Support\MontantEnLettres;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Attachement au format Excel, avec les formules actives : cumul = somme des sites, montant = cumul × PU,
 * taux d'exécution, sous-total par chapitre, total HT, TVA et TTC.
 * Le fichier produit peut être relu par LecteurDevis.
 */
class ExportAttachement
{
    public const LIGNE_ENTETE = 6;

    private const MONTANT = '#,##0;\(#,##0\);\-';

    private const QUANTITE = '#,##0.###;\(#,##0.###\);\-';

    public function generer(Chantier $chantier, Attachement $att): Spreadsheet
    {
        $devis = $chantier->devis->appliquerAvenants($att->avenantsPrisEnCompte());
        $precedent = $att->precedent();
        $details = $att->details();
        $calcul = $devis->calculer($att->quantites(), $precedent?->quantites() ?? []);
        $sites = $devis->sites;

        $classeur = new Spreadsheet;
        $classeur->getProperties()->setCreator(config('btp.entreprise.nom'))->setTitle('Attachement n°'.$att->numero);
        $classeur->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
        $f = $classeur->getActiveSheet();
        $f->setTitle('Attachement');

        // Colonnes : A–F fixes, une par site, puis cumul, montant, taux, observations.
        $colSites = [];
        $n = 7;
        foreach ($sites as $s) {
            $colSites[$s->id] = Coordinate::stringFromColumnIndex($n++);
        }
        [$cCumul, $cMontant, $cTaux, $cObs] = array_map(fn ($i) => Coordinate::stringFromColumnIndex($n + $i), [0, 1, 2, 3]);

        // En-tête du document.
        $this->texte($f, 'A1', 'ATTACHEMENT N° '.str_pad((string) $att->numero, 2, '0', STR_PAD_LEFT).' — '.($devis->intitule ?: $chantier->nom).($att->estValide() ? '' : ' (BROUILLON)'));
        $this->texte($f, 'A2', 'Entreprise : '.config('btp.entreprise.nom'));
        $this->texte($f, 'A3', 'Marché : '.($chantier->marche?->reference ?? '—'));
        $this->texte($f, 'A4', "Date de l'attachement : ".$att->date_attachement->format('d/m/Y'));
        $f->mergeCells("A1:{$cObs}1");
        $f->getStyle('A1')->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
        $f->getStyle('A1')->getFont()->setSize(13);
        $f->getRowDimension(1)->setRowHeight(36);
        $f->getStyle('A1:A4')->getFont()->setBold(true);

        $e = self::LIGNE_ENTETE;
        $entetes = ['N°', 'Désignation', 'Unité', 'Qté marché', 'PU (FCFA)', 'Montant marché (FCFA)'];
        foreach ($sites as $s) {
            $entetes[] = 'Qté exécutée '.$s->nom;
        }
        array_push($entetes, 'Qté cumulée exécutée', 'Montant exécuté (FCFA)', "Taux d'exéc. (%)", 'Observations');
        foreach ($entetes as $i => $t) {
            $this->texte($f, Coordinate::stringFromColumnIndex($i + 1).$e, $t);
        }
        $this->fond($f, "A{$e}:{$cObs}{$e}", '1F4E78');
        $f->getStyle("A{$e}:{$cObs}{$e}")->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $f->getStyle("A{$e}:{$cObs}{$e}")->getAlignment()->setWrapText(true)
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
        $f->getRowDimension($e)->setRowHeight(48);

        // Corps : chapitres de premier niveau avec sous-total ; les postes sans chapitre vont droit au total.
        $r = $e + 1;
        $aSommer = [];   // lignes reprises dans le total général
        $chapitre = null; // [numéro, première ligne]
        $fermer = function () use (&$r, &$chapitre, &$aSommer, $f, $cMontant, $cTaux, $cCumul, $cObs) {
            if ($chapitre === null) {
                return;
            }
            [$num, $debut] = $chapitre;
            $fin = $r - 1;
            $this->total($f, $r, trim('SOUS TOTAL '.$num), "=SUM(F{$debut}:F{$fin})", "=SUM({$cMontant}{$debut}:{$cMontant}{$fin})", $cMontant, $cTaux, $cCumul, $cObs, 'F2F2F2');
            $aSommer[] = $r++;
            $chapitre = null;
        };

        foreach ($devis->lignes as $l) {
            if ($l->parent_id === null) {
                $fermer();
            }
            $this->texte($f, "A{$r}", (string) $l->numero);
            $this->texte($f, "B{$r}", $l->designation);
            $f->getStyle("B{$r}")->getAlignment()->setIndent(max(0, $l->niveau - 2));

            if (! $l->estPoste()) {
                $this->fond($f, "A{$r}:{$cObs}{$r}", $l->parent_id === null ? 'D9E1F2' : 'EEF2F9');
                $f->getStyle("A{$r}:B{$r}")->getFont()->setBold(true);
                if ($l->parent_id === null) {
                    $chapitre = [$l->numero, $r + 1];
                }
                $r++;

                continue;
            }

            $this->texte($f, "C{$r}", (string) $l->unite);
            $f->setCellValue("D{$r}", $l->estPm() ? 'PM' : (float) $l->quantite);
            if ($l->prix_unitaire !== null) {
                $f->setCellValue("E{$r}", (float) $l->prix_unitaire);
            }
            $f->setCellValue("F{$r}", $l->estPm() ? 0 : "=D{$r}*N(E{$r})");

            $d = $details[$l->id] ?? null;
            $cumul = (float) ($d['cumul'] ?? 0);
            $somme = null;
            foreach ($colSites as $id => $c) {
                $q = (float) ($d['sites'][$id] ?? 0);
                $somme += $q;
                $f->setCellValue("{$c}{$r}", $q);
            }
            // Cumul corrigé à la main (forfait partagé entre sites…) : on écrit la valeur, pas la somme.
            $f->setCellValue("{$cCumul}{$r}", $somme !== null && abs($somme - $cumul) < 1e-6
                ? '=SUM('.reset($colSites).$r.':'.end($colSites).$r.')'
                : $cumul);
            $f->setCellValue("{$cMontant}{$r}", "={$cCumul}{$r}*N(E{$r})");
            $f->setCellValue("{$cTaux}{$r}", "=IF(N(D{$r})=0,\"\",{$cCumul}{$r}/D{$r})");
            if ($d['observation'] ?? null) {
                $this->texte($f, "{$cObs}{$r}", $d['observation']);
                $this->fond($f, "{$cObs}{$r}", 'FFF2CC');
            }
            // Cellules de saisie en bleu sur jaune, comme les fichiers du projet.
            $saisie = $colSites ? reset($colSites).$r.':'.end($colSites).$r : $cCumul.$r;
            $this->fond($f, $saisie, 'FFF2CC');
            $f->getStyle($saisie)->getFont()->getColor()->setRGB('0000FF');
            if ($chapitre === null) {
                $aSommer[] = $r;
            }
            $r++;
        }
        $fermer();

        // Totaux.
        $somme = fn (string $c) => $aSommer ? '='.implode('+', array_map(fn ($x) => $c.$x, $aSommer)) : 0;
        $ht = $r;
        $this->total($f, $r++, 'TOTAL GENERAL HT', $somme('F'), $somme($cMontant), $cMontant, $cTaux, $cCumul, $cObs, 'D9E1F2');
        $taux = (float) $devis->taux_tva;
        $this->total($f, $r++, 'TVA '.$devis->tauxTvaTexte().'%', "=ROUND(F{$ht}*{$taux}/100,0)", "=ROUND({$cMontant}{$ht}*{$taux}/100,0)", $cMontant, null, $cCumul, $cObs, 'F2F2F2');
        $ttc = $r;
        $this->total($f, $r++, 'TOTAL GENERAL TTC', "=F{$ht}+F".($ht + 1), "={$cMontant}{$ht}+{$cMontant}".($ht + 1), $cMontant, null, $cCumul, $cObs, 'D9E1F2');
        if ($precedent) {
            $this->total($f, $r++, "Cumul HT de l'attachement n°{$precedent->numero}", null, $calcul->totalPrecedent, $cMontant, null, $cCumul, $cObs, 'F2F2F2');
            $this->total($f, $r, 'Exécuté sur la période HT', null, "={$cMontant}{$ht}-{$cMontant}".($r - 1), $cMontant, null, $cCumul, $cObs, 'F2F2F2');
            $r++;
        }
        $fin = $r - 1;

        // Montant en lettres : si une quantité est changée dans Excel, la phrase devient un avertissement
        // au lieu de rester sur l'ancien montant.
        $montantTtc = $devis->ttc($calcul->totalRealise);
        $phrase = "Montant de l'attachement arrêté à la somme de : ".MontantEnLettres::fcfa($montantTtc).' TTC';
        $morceaux = implode('&', array_map(fn ($m) => '"'.str_replace('"', '""', $m).'"', mb_str_split($phrase, 200)));
        $r++;
        $f->setCellValue("A{$r}", '=IF(ROUND('.$cMontant.$ttc.',0)='.number_format($montantTtc, 0, '', '').",{$morceaux},\"Montant en lettres à mettre à jour : les quantités ont été modifiées depuis l'export.\")");
        $f->mergeCells("A{$r}:{$cObs}{$r}");
        $f->getStyle("A{$r}")->getFont()->setBold(true)->setItalic(true);
        $f->getStyle("A{$r}")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
        $f->getRowDimension($r)->setRowHeight(34);
        if ($calcul->depassementsFermes && $att->motif_depassement) {
            $r++;
            $this->texte($f, "A{$r}", 'Motif des dépassements de quantités : '.$att->motif_depassement);
            $f->mergeCells("A{$r}:{$cObs}{$r}");
            $f->getStyle("A{$r}")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
            $f->getRowDimension($r)->setRowHeight(34);
        }
        if ($att->observations) {
            $r++;
            $this->texte($f, "A{$r}", 'Observations : '.$att->observations);
            $f->mergeCells("A{$r}:{$cObs}{$r}");
            $f->getStyle("A{$r}")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
            $f->getRowDimension($r)->setRowHeight(34);
        }
        $r += 2;
        $client = $chantier->marche?->client?->nom;
        $this->texte($f, "A{$r}", "L'Entreprise");
        $this->texte($f, "D{$r}", 'Le Contrôleur'.($att->controleur ? ' / '.$att->controleur : ''));
        $this->texte($f, "{$cMontant}{$r}", "Le Maître d'Ouvrage".($client ? ' / '.$client : ''));
        $f->getStyle("A{$r}:{$cObs}{$r}")->getFont()->setBold(true);

        // Mise en forme.
        $debut = $e + 1;
        $f->getStyle("A{$e}:{$cObs}{$fin}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('BFBFBF');
        $f->getStyle("D{$debut}:D{$fin}")->getNumberFormat()->setFormatCode('#,##0.###');
        $f->getStyle("E{$debut}:F{$fin}")->getNumberFormat()->setFormatCode(self::MONTANT);
        $f->getStyle("G{$debut}:{$cCumul}{$fin}")->getNumberFormat()->setFormatCode(self::QUANTITE);
        $f->getStyle("{$cMontant}{$debut}:{$cMontant}{$fin}")->getNumberFormat()->setFormatCode(self::MONTANT);
        $f->getStyle("{$cTaux}{$debut}:{$cTaux}{$fin}")->getNumberFormat()->setFormatCode('0.0%');
        $f->getStyle("C{$debut}:D{$fin}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $f->getStyle("A{$debut}:{$cObs}{$fin}")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $f->getStyle("B{$debut}:B{$fin}")->getAlignment()->setWrapText(true);
        $f->getStyle("{$cObs}{$debut}:{$cObs}{$fin}")->getAlignment()->setWrapText(true);
        $largeurs = ['A' => 7, 'B' => 52, 'C' => 8, 'D' => 10, 'E' => 13, 'F' => 17, $cCumul => 13, $cMontant => 17, $cTaux => 10, $cObs => 30];
        foreach ($colSites as $c) {
            $largeurs[$c] = 13;
        }
        foreach ($largeurs as $c => $w) {
            $f->getColumnDimension($c)->setWidth($w);
        }
        $f->freezePane("C{$debut}");
        $f->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToWidth(1)->setFitToHeight(0)->setRowsToRepeatAtTopByStartAndEnd($e, $e);
        $f->setSelectedCell('A1');

        return $classeur;
    }

    private function total(Worksheet $f, int $r, string $libelle, mixed $marche, mixed $execute, string $cMontant, ?string $cTaux, string $cCumul, string $cObs, string $fond): void
    {
        $this->texte($f, "A{$r}", $libelle);
        $f->mergeCells("A{$r}:E{$r}");
        if ($marche !== null) {
            $f->setCellValue("F{$r}", $marche);
        }
        $f->setCellValue("{$cMontant}{$r}", $execute);
        if ($cTaux !== null) {
            $f->setCellValue("{$cTaux}{$r}", "=IF(F{$r}=0,\"\",{$cMontant}{$r}/F{$r})");
        }
        $f->getStyle("A{$r}:{$cObs}{$r}")->getFont()->setBold(true);
        $this->fond($f, "A{$r}:{$cObs}{$r}", $fond);
    }

    /** Texte écrit tel quel : une désignation commençant par « = » ou « 2.1 » ne doit pas être interprétée. */
    private function texte(Worksheet $f, string $cellule, string $valeur): void
    {
        $f->setCellValueExplicit($cellule, $valeur, DataType::TYPE_STRING);
    }

    private function fond(Worksheet $f, string $plage, string $rgb): void
    {
        $f->getStyle($plage)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($rgb);
    }
}
