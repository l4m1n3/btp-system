<?php

namespace App\Services\Devis;

use App\Models\Chantier;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Modèle Excel de devis quantitatif et estimatif (DQE), structuré exactement comme l'attend
 * LecteurDevis : une ligne d'en-tête N° / Désignation / Unité / Quantité / Prix unitaire / Montant,
 * des chapitres numérotés (1, 1.1…), des postes, puis TOTAL GÉNÉRAL HT.
 */
class ModeleDevis
{
    public const LIGNE_ENTETE = 6;

    private const NAVY = '0A0F1A';

    private const BLEU = '1D4ED8';

    private const BLEU_CLAIR = 'EEF4FF';

    private const SAISIE = 'FFFBEB';   // cellules à remplir

    /** Lignes d'exemple : [type, n°, désignation, unité, quantité, prix unitaire]. */
    private const EXEMPLE = [
        ['titre', '1', 'INSTALLATION DE CHANTIER', null, null, null],
        ['poste', '1.1', 'Amenée et repli du matériel', 'ff', 1, 1500000],
        ['poste', '1.2', 'Implantation des ouvrages', 'ff', 1, 350000],
        ['titre', '2', 'TERRASSEMENTS', null, null, null],
        ['poste', '2.1', 'Fouilles en rigole en terrain ordinaire', 'm³', 120, 4500],
        ['poste', '2.2', 'Remblai compacté en couches de 20 cm', 'm³', 80, 3000],
        ['poste', '2.3', 'Évacuation des déblais excédentaires', 'm³', 'PM', 2500],
        ['titre', '3', 'BÉTON ET BÉTON ARMÉ', null, null, null],
        ['titre', '3.1', 'Fondations', null, null, null],
        ['poste', '3.1.1', 'Béton de propreté dosé à 150 kg/m³', 'm³', 6, 65000],
        ['poste', '3.1.2', 'Béton armé pour semelles dosé à 350 kg/m³', 'm³', 18, 145000],
        ['titre', '3.2', 'Élévation', null, null, null],
        ['poste', '3.2.1', 'Béton armé pour poteaux et chaînages', 'm³', 9, 160000],
    ];

    public function generer(?Chantier $chantier = null, float $tauxTva = 19): Spreadsheet
    {
        $classeur = new Spreadsheet();
        $classeur->getProperties()->setCreator(config('btp.entreprise.nom'))->setTitle('Modèle de devis (DQE)');
        $classeur->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);

        $this->feuilleDevis($classeur->getActiveSheet(), $chantier, $tauxTva);
        $this->feuilleModeEmploi($classeur->createSheet());
        $classeur->setActiveSheetIndex(0);

        return $classeur;
    }

    private function feuilleDevis(Worksheet $f, ?Chantier $chantier, float $tauxTva): void
    {
        $f->setTitle('Devis');
        $e = self::LIGNE_ENTETE;

        // En-tête du document. La ligne 3 sert de titre du devis à l'import (« Travaux de … »).
        $f->setCellValue('A1', mb_strtoupper(config('btp.entreprise.nom')));
        $f->setCellValue('A2', 'DEVIS QUANTITATIF ET ESTIMATIF');
        $f->setCellValue('A3', $chantier ? 'Travaux : '.$chantier->nom.($chantier->localisation ? ' — localité de '.$chantier->localisation : '') : 'Travaux de … — localité de …');
        $f->setCellValue('A4', 'Montants en F CFA hors taxes. Remplissez les cellules jaunes ; les montants et totaux se calculent seuls.');
        foreach (['A1:G1', 'A2:G2', 'A3:G3', 'A4:G4'] as $plage) {
            $f->mergeCells($plage);
        }
        $f->getStyle('A1')->getFont()->setBold(true)->setSize(12)->getColor()->setRGB(self::NAVY);
        $f->getStyle('A2')->getFont()->setBold(true)->setSize(15)->getColor()->setRGB(self::BLEU);
        $f->getStyle('A3')->getFont()->setBold(true)->setSize(12);
        $f->getStyle('A3')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::SAISIE);
        $f->getStyle('A4')->getFont()->setItalic(true)->setSize(9)->getColor()->setRGB('64748B');

        // Ligne d'en-tête reconnue par l'import.
        $entetes = ['N°', 'Désignation', 'Unité', 'Quantité', 'Prix unitaire (F CFA)', 'Montant (F CFA)', 'Qté réalisée (facultatif)'];
        $f->fromArray($entetes, null, 'A'.$e);
        $style = $f->getStyle("A{$e}:G{$e}");
        $style->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::NAVY);
        $style->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $f->getStyle("G{$e}")->getFill()->getStartColor()->setRGB('475569');
        $f->getRowDimension($e)->setRowHeight(32);

        $r = $e + 1;
        $premier = $r;
        foreach (self::EXEMPLE as [$type, $num, $des, $unite, $qte, $pu]) {
            $f->setCellValueExplicit("A{$r}", $num, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $f->setCellValue("B{$r}", $des);
            if ($type === 'titre') {
                $niveau = substr_count($num, '.');
                $f->getStyle("A{$r}:G{$r}")->getFont()->setBold(true);
                $f->getStyle("A{$r}:G{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($niveau === 0 ? 'DBE7FE' : self::BLEU_CLAIR);
                $f->getStyle("B{$r}")->getAlignment()->setIndent($niveau);
            } else {
                $f->setCellValue("C{$r}", $unite);
                $f->setCellValue("D{$r}", $qte);
                $f->setCellValue("E{$r}", $pu);
                $f->setCellValue("F{$r}", "=IF(ISNUMBER(D{$r}),D{$r}*E{$r},0)");
                $f->getStyle("C{$r}:E{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::SAISIE);
                $f->getStyle("B{$r}")->getAlignment()->setIndent(substr_count($num, '.'));
            }
            $r++;
        }
        // Lignes vides prêtes à remplir (formule déjà en place).
        $vides = 25;
        for ($i = 0; $i < $vides; $i++, $r++) {
            $f->setCellValue("F{$r}", "=IF(ISNUMBER(D{$r}),D{$r}*E{$r},0)");
            $f->getStyle("C{$r}:E{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::SAISIE);
        }
        $dernier = $r - 1;

        // Totaux : le total HT sert de contrôle à l'import ; TVA et TTC sont ignorés (recalculés).
        $totaux = [
            ['TOTAL GÉNÉRAL HT', "=SUM(F{$premier}:F{$dernier})"],
            ['TVA ('.rtrim(rtrim(number_format($tauxTva, 2, ',', ''), '0'), ',').' %)', '=ROUND(F'.$r.'*'.($tauxTva / 100).',0)'],
            ['TOTAL TTC', '=F'.$r.'+F'.($r + 1)],
        ];
        foreach ($totaux as $i => [$libelle, $formule]) {
            $f->setCellValue("B{$r}", $libelle);
            $f->setCellValue("F{$r}", $formule);
            $f->getStyle("A{$r}:G{$r}")->getFont()->setBold(true);
            $f->getStyle("A{$r}:G{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($i === 0 ? 'DBE7FE' : 'F1F5F9');
            $f->getStyle("B{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $r++;
        }
        $fin = $r - 1;

        // Mise en forme.
        $f->getStyle("A{$e}:G{$fin}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
        $f->getStyle("D".($e + 1).":G{$fin}")->getNumberFormat()->setFormatCode('#,##0.##;-#,##0.##;""');
        $f->getStyle("E".($e + 1).":F{$fin}")->getNumberFormat()->setFormatCode('#,##0;-#,##0;""');
        $f->getStyle("C".($e + 1).":C{$fin}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $f->getStyle("B".($e + 1).":B{$fin}")->getAlignment()->setWrapText(true);
        foreach (['A' => 9, 'B' => 58, 'C' => 9, 'D' => 12, 'E' => 17, 'F' => 19, 'G' => 13] as $col => $largeur) {
            $f->getColumnDimension($col)->setWidth($largeur);
        }
        $f->freezePane('A'.($e + 1));
        $f->getPageSetup()->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_PORTRAIT)->setFitToWidth(1)->setFitToHeight(0);
        $f->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($e, $e);

        // Unités proposées (liste déroulante, saisie libre acceptée).
        $validation = new DataValidation();
        $validation->setType(DataValidation::TYPE_LIST)->setAllowBlank(true)->setShowDropDown(true)
            ->setErrorStyle(DataValidation::STYLE_INFORMATION)->setShowErrorMessage(false)
            ->setFormula1("\"ff,u,ens,m,ml,m²,m³,kg,t,l,j,h,forfait\"");
        $f->setDataValidation('C'.($e + 1).':C'.($dernier), $validation);
        $f->setSelectedCell('B'.($e + 1));
    }

    private function feuilleModeEmploi(Worksheet $f): void
    {
        $f->setTitle("Mode d'emploi");
        $lignes = [
            ['MODE D\'EMPLOI DU MODÈLE DE DEVIS', true],
            ['', false],
            ['1. Remplacez les lignes d\'exemple de l\'onglet « Devis » par vos propres chapitres et postes.', false],
            ['2. Ne modifiez pas la ligne d\'en-tête (N°, Désignation, Unité, Quantité, Prix unitaire, Montant) : l\'import s\'en sert pour repérer les colonnes.', false],
            ['3. Chapitre : un numéro (1, 2, 3…) et un intitulé, sans unité ni quantité. Sous-chapitre : 3.1, 3.2…', false],
            ['4. Poste : un numéro (1.1, 3.1.2…), la désignation, l\'unité, la quantité et le prix unitaire.', false],
            ['5. Quantité non chiffrée : écrivez PM (pour mémoire). Le poste est repris à 0 et payé seulement s\'il est réalisé.', false],
            ['6. Une précision sur un poste peut être écrite sur la ligne suivante, dans la colonne Désignation, sans numéro.', false],
            ['7. Pour ajouter des lignes, insérez-les au-dessus de « TOTAL GÉNÉRAL HT » et recopiez la formule de la colonne Montant.', false],
            ['8. Le total HT du fichier sert de contrôle : l\'application recalcule tout (quantité × prix unitaire) et signale les écarts.', false],
            ['9. Colonne « Qté réalisée » (facultative) : si vous la remplissez, l\'import propose de créer l\'attachement n°1 avec ces quantités.', false],
            ['    Un même devis exécuté sur plusieurs sites : remplacez cette colonne par une colonne « Qté exécutée NomDuSite » par site.', false],
            ['10. Plusieurs ouvrages ou sites : copiez l\'onglet « Devis » (un onglet par ouvrage), en changeant le titre en ligne 3. À l\'import, cochez ceux à reprendre.', false],
            ['', false],
            ['Ensuite : Chantiers › votre chantier › onglet Devis › « Importer le devis (Excel) », déposez le fichier, vérifiez l\'aperçu et les totaux, puis importez.', true],
        ];
        foreach ($lignes as $i => [$texte, $gras]) {
            $f->setCellValue('A'.($i + 1), $texte);
            $f->getStyle('A'.($i + 1))->getFont()->setBold($gras);
        }
        $f->getStyle('A1')->getFont()->setSize(14)->getColor()->setRGB(self::BLEU);
        $f->getColumnDimension('A')->setWidth(130);
        $f->getStyle('A1:A'.count($lignes))->getAlignment()->setWrapText(true);
    }
}
