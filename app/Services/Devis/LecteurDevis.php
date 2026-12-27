<?php

namespace App\Services\Devis;

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Lit un devis quantitatif et estimatif (DQE) depuis un fichier Excel, quel que soit son gabarit.
 *
 * Gère les variantes rencontrées : ligne d'en-tête n'importe où (sur 1 ou 2 lignes), libellés de colonnes
 * variés (Qté / Qtté / Quantité / Quatité, « PU en chiffres », « Prix unitaire », « PU en lettres » ignoré…),
 * plusieurs devis dans une même feuille (un bloc par site), numérotation 0 / 2.1 / II.1 / « SÉRIE 1 »,
 * quantités « PM », sous-lignes sans numéro, descriptions sur la ligne suivante, sous-totaux / TVA / TTC
 * ignorés (recalculés), colonne « Qté réalisée » (attachement), colonnes « Qté exécutée <site> » (une par site)
 * avec « Qté cumulée exécutée », remarques en marge, formules liées à d'autres classeurs
 * (on lit la dernière valeur calculée enregistrée dans le fichier).
 *
 * Résultat : une liste de blocs, chacun = un devis potentiel.
 */
class LecteurDevis
{
    private const MAX_LIGNES = 5000;

    private const MAX_COLONNES = 26;

    private const REALISE = '/^(q|qté|qtt|quant).*(r[ée]alis|ex[ée]cut)/u';

    /** @return list<array<string,mixed>> */
    public function lire(string $chemin): array
    {
        $reader = IOFactory::createReaderForFile($chemin);
        $reader->setReadDataOnly(false); // garder les formules pour lire leur dernière valeur calculée
        $classeur = $reader->load($chemin);

        $blocs = [];
        foreach ($classeur->getWorksheetIterator() as $index => $feuille) {
            if ($feuille->getSheetState() !== Worksheet::SHEETSTATE_VISIBLE) {
                continue;
            }
            foreach ($this->lireFeuille($feuille) as $bloc) {
                $bloc['cle'] = $index . ':' . $bloc['ligne_entete'];
                $blocs[] = $bloc;
            }
        }
        $classeur->disconnectWorksheets();

        return $blocs;
    }

    /** @return list<array<string,mixed>> */
    private function lireFeuille(Worksheet $feuille): array
    {
        $grille = $this->grille($feuille);
        $entetes = [];
        foreach ($grille as $r => $cellules) {
            if ($colonnes = $this->detecterEntete($grille, $r)) {
                $entetes[] = ['ligne' => $r, 'colonnes' => $colonnes];
            }
        }

        $blocs = [];
        $nums = array_keys($grille);
        $derniere = $nums ? max($nums) : 0;
        foreach ($entetes as $i => $e) {
            $fin = isset($entetes[$i + 1]) ? $entetes[$i + 1]['ligne'] - 1 : $derniere;
            $bloc = $this->lireBloc($grille, $e['ligne'], $e['colonnes'], $fin);
            if ($bloc['nb_postes'] === 0) {
                continue;
            }
            $bloc['feuille'] = $feuille->getTitle();
            $bloc['titre'] = $this->titreBloc($grille, $e['ligne'], $entetes[$i - 1]['ligne'] ?? 0, $feuille->getTitle()) ?? $feuille->getTitle();
            $bloc['ligne_entete'] = $e['ligne'];
            $bloc['date_attachement'] = $this->dateAttachement($grille, $e['ligne'], $entetes[$i - 1]['ligne'] ?? 0);
            $blocs[] = $bloc;
        }

        return $blocs;
    }

    /** @return array<int,array<int,mixed>> ligne => [colonne => valeur] (cellules non vides seulement) */
    private function grille(Worksheet $feuille): array
    {
        $grille = [];
        $maxL = min($feuille->getHighestDataRow(), self::MAX_LIGNES);
        $maxC = min(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($feuille->getHighestDataColumn()), self::MAX_COLONNES);
        for ($r = 1; $r <= $maxL; $r++) {
            for ($c = 1; $c <= $maxC; $c++) {
                $cell = $feuille->getCell([$c, $r]);
                $v = $this->valeur($cell);
                if ($v !== null) {
                    $grille[$r][$c] = $v;
                }
            }
        }

        return $grille;
    }

    private function valeur(Cell $cell): mixed
    {
        $v = $cell->getValue();
        if ($v instanceof RichText) {
            $v = $v->getPlainText();
        }
        if (is_string($v) && str_starts_with($v, '=')) {
            // Formule : valeur enregistrée par Excel (fonctionne aussi avec des liens vers d'autres fichiers).
            $v = $cell->getOldCalculatedValue();
            if ($v === null) {
                try {
                    $v = $cell->getCalculatedValue();
                } catch (\Throwable) {
                    $v = null;
                }
            }
            if (is_string($v) && str_starts_with($v, '#')) {
                $v = null; // #REF!, #N/A…
            }
        }
        if (is_string($v)) {
            $v = trim(preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $v));
            if ($v === '') {
                return null;
            }
        }
        if (is_bool($v)) {
            return null;
        }

        return $v;
    }

    /**
     * Une ligne d'en-tête contient « Désignation » et une colonne de quantité.
     *
     * @return array<string,int>|null colonnes : numero, designation, unite, quantite, pu, montant, realise
     */
    private function detecterEntete(array $grille, int $r): ?array
    {
        $ligne = $grille[$r] ?? [];
        $des = null;
        foreach ($ligne as $c => $v) {
            if (is_string($v) && preg_match('/d[ée]signation/iu', $v)) {
                $des = $c;
                break;
            }
        }
        if ($des === null) {
            return null;
        }

        // En-tête éventuellement sur deux lignes (« PRIX » / « Unitaire | Total », « Montant » / « (F CFA) »).
        $suivante = $grille[$r + 1] ?? [];
        $deuxLignes = $suivante !== [] && collect($suivante)->every(fn($v) => is_string($v) && ! is_numeric(str_replace([' ', ','], ['', '.'], $v)))
            && collect($suivante)->contains(fn($v) => preg_match('/unitaire|total|f\s?cfa|chiffres|montant/iu', $v));
        $textes = [];
        foreach (array_unique(array_merge(array_keys($ligne), $deuxLignes ? array_keys($suivante) : [])) as $c) {
            $textes[$c] = mb_strtolower(trim(($ligne[$c] ?? '') . ' ' . ($deuxLignes ? ($suivante[$c] ?? '') : '')));
        }
        ksort($textes);

        $trouver = function (string $motif, ?string $exclure = null) use ($textes): ?int {
            foreach ($textes as $c => $t) {
                if (preg_match($motif, $t) && ($exclure === null || ! preg_match($exclure, $t))) {
                    return $c;
                }
            }

            return null;
        };

        $col = [
            'designation' => $des,
            'quantite' => $trouver('/^(q\.?\s?t|qté|qtt|quant|quat)/u', '/r[ée]alis|ex[ée]cut/u'),
            'realise' => $trouver(self::REALISE),
            'unite' => $trouver('/^(u\.?|unit[ée]s?)(\s|$)/u'),
            'pu' => $trouver('/(\bp\.?\s?u\b|prix\s+unit|unitaire)/u', '/lettre/u'),
            'montant' => $trouver('/(montant|prix\s*total|\bp\.?\s?t\.?t\.?l|^total|prix total)/u', '/r[ée]alis/u'),
            'numero' => $trouver('/^(n\s?[°ºo]|n°|no\b|réf|ref|item|prix n)/u'),
        ];
        if ($col['quantite'] === null) {
            return null; // bordereau des prix unitaires (pas de quantités) : ignoré
        }
        // Montant : la première colonne « total » après le prix unitaire.
        if ($col['montant'] !== null && $col['pu'] !== null && $col['montant'] < $col['pu']) {
            foreach ($textes as $c => $t) {
                if ($c > $col['pu'] && preg_match('/montant|total/u', $t) && ! preg_match('/r[ée]alis|lettre/u', $t)) {
                    $col['montant'] = $c;
                    break;
                }
            }
        }
        // Attachement multi-sites : « Qté exécutée Illatunfa », « Qté exécutée Irrigan », « Qté cumulée exécutée ».
        $cumul = $trouver('/^(q|qté|qtt|quant).*cumul/u');
        $sites = [];
        foreach ($textes as $c => $t) {
            if ($c !== $cumul && preg_match(self::REALISE, $t)) {
                $nom = $this->nomSite(trim(($ligne[$c] ?? '').' '.($deuxLignes ? ($suivante[$c] ?? '') : '')));
                if ($nom !== null && ! in_array($nom, $sites, true)) {
                    $sites[$c] = $nom;
                }
            }
        }
        $col['sites'] = count($sites) > 1 || ($sites && $cumul !== null) ? $sites : [];
        if ($cumul !== null || $col['sites']) {
            $col['realise'] = $cumul; // à défaut de cumul : somme des sites
        }
        // Remarques : colonne « Observations », sinon le texte écrit en marge à droite du tableau.
        $col['observation'] = $trouver('/^(observation|remarque|commentaire)/u');
        $col['marge'] = max(array_keys($textes));
        $col['numero'] ??= $des > 1 ? $des - 1 : null;
        $col['fin_entete'] = $deuxLignes ? $r + 1 : $r;

        return $col;
    }

    private function lireBloc(array $grille, int $entete, array $col, int $fin): array
    {
        $lignes = [];
        $pile = [];          // titres ouverts : [index dans $lignes, niveau]
        $decalage = 0;       // +1 sous un grand titre non numéroté (« SÉRIE 1 : … »)
        $totalFichier = null;
        $ferme = false;
        $avert = [];
        $dernierType = null;
        $cumulsCorriges = [];

        for ($r = $col['fin_entete'] + 1; $r <= $fin; $r++) {
            $cells = $grille[$r] ?? [];
            if ($cells === [] || $ferme) {
                continue;
            }
            $num = $this->texte($cells[$col['numero']] ?? null);
            $des = $this->texte($cells[$col['designation']] ?? null);
            $unite = $this->texte($cells[$col['unite']] ?? null);
            $qBrut = $cells[$col['quantite']] ?? null;
            $pu = $col['pu'] ? $this->nombre($cells[$col['pu']] ?? null) : null;
            $montant = $col['montant'] ? $this->nombre($cells[$col['montant']] ?? null) : null;

            // Titre écrit dans la colonne N° (fusionnée) : « I — INSTALLATION DU CHANTIER ».
            if ($des === null && $num !== null && mb_strlen($num) > 6 && ! is_numeric($num)) {
                if (preg_match('/^([IVXLC]+|\d+(?:\s*\.\s*\d+)*)\s*[—–\-:.)]\s*(.+)$/u', $num, $m)) {
                    [$num, $des] = [$m[1], $m[2]];
                } else {
                    [$num, $des] = [null, $num];
                }
            }
            $libelleLigne = $des ?? $num ?? $this->premierTexte($cells);
            if ($libelleLigne === null) {
                continue;
            }

            // Sous-totaux, totaux, TVA, mentions finales : ignorés (recalculés).
            if (
                preg_match('/^(sous[\s-]*total|total|montant\s+total|t\.?v\.?a|ttc|arr[êe]t[ée]|fait\s+[àa]|signature|net\s+[àa]\s+payer|montant\s+ht)/iu', $libelleLigne)
                || ($num !== null && preg_match('/^(sous[\s-]*total|total)/iu', $num))
            ) {
                $t = ($num ?? '') . ' ' . ($des ?? '');
                if (
                    preg_match('/total\s*(g[ée]n\S*ral\s*(ht|h\.t)?\s*$|g[ée]n\S*ral\s+ht|hors\s+taxes?|ht\b)|^montant\s+total/iu', trim($t))
                    && ! preg_match('/ttc|sous/iu', $t)
                ) {
                    $totalFichier ??= $montant ?? $this->dernierNombre($cells);
                    $ferme = true;
                }
                $dernierType = 'total';

                continue;
            }

            $q = $this->quantite($qBrut);
            $estPoste = $unite !== null || $q['valeur'] !== null || $q['pm'];
            $num = $num !== null ? $this->normaliserNumero($num) : null;

            if ($estPoste) {
                // Un poste numéroté « 6 » après le chapitre « 5.2 » remonte au niveau correspondant
                // (sauf s'il porte le même numéro que son titre : « I — INSTALLATION » / poste « I »).
                if ($num !== null) {
                    $niv = $this->niveauNumero($num) + $decalage;
                    while ($pile && end($pile)[1] >= $niv && $lignes[end($pile)[0]]['numero'] !== $num) {
                        array_pop($pile);
                    }
                }
                $parent = $pile ? end($pile)[0] : null;
                $parSite = [];
                foreach ($col['sites'] as $c => $nom) {
                    if (($qs = $this->nombre($cells[$c] ?? null)) !== null) {
                        $parSite[$nom] = $qs;
                    }
                }
                $somme = CalculDevis::sommeSites($parSite);
                $realise = $col['realise'] ? $this->nombre($cells[$col['realise']] ?? null) : null;
                if ($realise !== null && $somme !== null && abs($realise - $somme) > 1e-6) {
                    $cumulsCorriges[] = $num ?? $des;
                }
                $lignes[] = [
                    'type' => 'poste',
                    'niveau' => ($pile ? end($pile)[1] : 0) + 1,
                    'parent' => $parent,
                    'numero' => $num,
                    'designation' => $des ?? $num ?? '—',
                    'description' => null,
                    'unite' => $unite,
                    'quantite' => $q['valeur'],
                    'pm' => $q['pm'] || ($q['valeur'] === null),
                    'prix_unitaire' => $pu,
                    'montant_fichier' => $montant,
                    'quantite_realisee' => $realise ?? $somme,
                    'quantites_sites' => $parSite,
                    'observation' => $this->observation($cells, $col),
                    'ligne' => $r,
                ];
                $dernierType = 'poste';

                continue;
            }

            // Description d'un poste écrite sur la ligne suivante.
            if ($num === null && $des !== null && $dernierType === 'poste' && ! $this->estMajuscules($des)) {
                $i = array_key_last($lignes);
                $lignes[$i]['description'] = trim(($lignes[$i]['description'] ?? '') . ' ' . $des);

                continue;
            }

            // Titre (chapitre / sous-chapitre).
            if ($num === null) {
                if ($this->estMajuscules($des) || ! $pile) {
                    $niveau = 1;
                    $decalage = 1;
                } else {
                    $niveau = end($pile)[1] + 1;
                }
            } else {
                $niveau = $this->niveauNumero($num) + $decalage;
            }
            $niveau = max(1, min($niveau, 6));
            while ($pile && end($pile)[1] >= $niveau) {
                array_pop($pile);
            }
            $lignes[] = [
                'type' => 'titre',
                'niveau' => $niveau,
                'parent' => $pile ? end($pile)[0] : null,
                'numero' => $num,
                'designation' => $des ?? $num,
                'description' => null,
                'unite' => null,
                'quantite' => null,
                'pm' => false,
                'prix_unitaire' => null,
                'montant_fichier' => null,
                'quantite_realisee' => null,
                'ligne' => $r,
            ];
            $pile[] = [array_key_last($lignes), $niveau];
            $dernierType = 'titre';
        }

        $lignes = $this->retirerTitresVides($lignes);

        // Contrôles.
        $postes = array_filter($lignes, fn($l) => $l['type'] === 'poste');
        $totalCalcule = 0.0;
        $ecartsLignes = 0;
        $sansPrix = 0;
        foreach ($postes as $p) {
            $m = round((float) $p['quantite'] * (float) $p['prix_unitaire'], 2);
            $totalCalcule += $m;
            if ($p['prix_unitaire'] === null && ! $p['pm']) {
                $sansPrix++;
            }
            if ($p['montant_fichier'] !== null && abs($p['montant_fichier'] - $m) > 1) {
                $ecartsLignes++;
            }
        }
        if ($sansPrix > 0) {
            $avert[] = $sansPrix === count($postes) ? 'Aucun prix unitaire : devis non chiffré.' : "$sansPrix poste(s) sans prix unitaire.";
        }
        if ($ecartsLignes > 0) {
            $avert[] = "$ecartsLignes ligne(s) où le montant du fichier ≠ quantité × prix unitaire.";
        }
        if ($totalFichier !== null && abs($totalFichier - $totalCalcule) > 1) {
            $avert[] = 'Le total HT du fichier (' . number_format($totalFichier, 0, ',', ' ') . ') diffère du total recalculé (' . number_format($totalCalcule, 0, ',', ' ') . ').';
        }

        if ($cumulsCorriges) {
            $avert[] = 'Qté cumulée du fichier ≠ somme des sites pour '.implode(', ', $cumulsCorriges).' : la valeur du fichier est conservée.';
        }

        $realises = array_filter($postes, fn($p) => $p['quantite_realisee'] !== null);

        return [
            'lignes' => array_values($lignes),
            'nb_postes' => count($postes),
            'total_calcule' => round($totalCalcule, 2),
            'total_fichier' => $totalFichier,
            'avertissements' => $avert,
            'a_quantites_realisees' => count($realises) > 0,
            'sites' => array_values($col['sites']),
        ];
    }

    /** « Qté exécutée Illatunfa » → « Illatunfa » ; null si la colonne ne désigne pas un site. */
    private function nomSite(string $entete): ?string
    {
        $nom = preg_replace(['/^q\S*\s*/iu', '/(r[ée]alis|ex[ée]cut)\S*/iu', '/\([^)]*\)/u'], ' ', $entete);
        $nom = trim(preg_replace('/\s+/u', ' ', $nom), " \t-:/.");
        $nom = trim(preg_replace('/^[–—]+|[–—]+$/u', '', $nom));
        if ($nom === '' || preg_match('/pr[ée]c[ée]d|ant[ée]rieur|p[ée]riode|\bmois\b|cumul|total|attachement|d[ée]compte|actuel|pr[ée]sent|restant|^%$/iu', $nom)) {
            return null;
        }

        return mb_substr($nom, 0, 60);
    }

    private function observation(array $cells, array $col): ?string
    {
        if ($col['observation'] !== null) {
            return $this->texte($cells[$col['observation']] ?? null);
        }
        foreach ($cells as $c => $v) {
            if ($c > $col['marge'] && is_string($v) && $this->nombre($v) === null) {
                return $this->texte($v);
            }
        }

        return null;
    }

    /** « Date de l'attachement : 30/11/2026 » au-dessus du tableau ; ignorée si elle est dans le futur. */
    private function dateAttachement(array $grille, int $entete, int $limite): ?string
    {
        for ($r = $entete - 1; $r > $limite; $r--) {
            foreach ($grille[$r] ?? [] as $v) {
                if (is_string($v) && preg_match('/date.*attachement\D*(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{4})/iu', $v, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
                    $date = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);

                    return $date <= now()->toDateString() ? $date : null;
                }
            }
        }

        return null;
    }

    /** Supprime les titres sans aucun poste en dessous (« RÉCAPITULATIF », intitulés orphelins). */
    private function retirerTitresVides(array $lignes): array
    {
        $utile = [];
        foreach ($lignes as $i => $l) {
            if ($l['type'] === 'poste') {
                $p = $l['parent'];
                while ($p !== null && ! isset($utile[$p])) {
                    $utile[$p] = true;
                    $p = $lignes[$p]['parent'];
                }
            }
        }
        $nouveaux = [];
        $correspondance = [];
        foreach ($lignes as $i => $l) {
            if ($l['type'] === 'titre' && ! isset($utile[$i])) {
                continue;
            }
            $l['parent'] = $l['parent'] !== null ? ($correspondance[$l['parent']] ?? null) : null;
            $correspondance[$i] = count($nouveaux);
            $nouveaux[] = $l;
        }

        return $nouveaux;
    }

    /** Titre du bloc : le texte le plus parlant juste au-dessus de l'en-tête (« LOT 1 : Travaux … localité de … »). */
    private function titreBloc(array $grille, int $entete, int $limite, string $feuille = ''): ?string
    {
        $candidats = [];
        for ($r = $entete - 1; $r > max($limite, $entete - 6); $r--) {
            foreach ($grille[$r] ?? [] as $v) {
                if (is_string($v) && mb_strlen($v) > 3 && ! preg_match('/^(sous[\s-]*total|total|tva|ttc|cadre\s+(de\s+)?devis|bordereau|devis\s+quantitatif|appel\s+d.offres|montants?\s+en)/iu', $v)) {
                    $candidats[] = $v;
                }
            }
        }
        // « ATTACHEMENT N° 01 — LOT 6 : … » : on garde l'intitulé des travaux.
        $candidats = array_map(fn ($c) => preg_replace('/^attachement\s*n\s*[°ºo]?\s*\d+\s*[—–:\-]\s*(?=\S)/iu', '', $c), $candidats);
        foreach ($candidats as $c) {
            if (preg_match('/lot\s*\d|localit|site|travaux|construction|r[ée]alisation|r[ée]habilitation|am[ée]nagement|option/iu', $c)) {
                return mb_strimwidth($c, 0, 250, '…');
            }
        }

        if ($feuille !== '' && ! preg_match('/^(feuil|sheet|tableau)\s*\d*$/iu', $feuille)) {
            return $feuille;
        }

        return $candidats ? mb_strimwidth(end($candidats), 0, 250, '…') : null;
    }

    private function texte(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        if (is_float($v) && floor($v) == $v) {
            $v = (int) $v;
        }
        $s = trim((string) $v);

        return $s === '' || $s === '-' ? null : $s;
    }

    private function premierTexte(array $cells): ?string
    {
        foreach ($cells as $v) {
            if (is_string($v) && trim($v) !== '') {
                return trim($v);
            }
        }

        return null;
    }

    private function nombre(mixed $v): ?float
    {
        return CalculDevis::nombre(is_string($v) ? preg_replace('/\s*(f\s?cfa|fcfa)$/iu', '', $v) : $v);
    }

    private function dernierNombre(array $cells): ?float
    {
        $n = null;
        foreach ($cells as $v) {
            if (($x = $this->nombre($v)) !== null) {
                $n = $x;
            }
        }

        return $n;
    }

    /** @return array{valeur: ?float, pm: bool} */
    private function quantite(mixed $v): array
    {
        if (is_string($v) && preg_match('/^p\.?\s?m\.?$/iu', trim($v))) {
            return ['valeur' => null, 'pm' => true];
        }

        return ['valeur' => $this->nombre($v), 'pm' => false];
    }

    /** « 3.5 .6 » → « 3.5.6 », « 2.1 » reste, « II.1 » reste. */
    private function normaliserNumero(string $num): string
    {
        $num = preg_replace('/\s*\.\s*/u', '.', trim($num));
        $num = preg_replace('/(\d)\s+(?=\d)/u', '$1.', $num); // « 3.2 3 » → « 3.2.3 »

        return mb_substr(rtrim($num, '.'), 0, 30);
    }

    private function niveauNumero(string $num): int
    {
        if (preg_match('/^[IVXLC]+$/u', $num)) {
            return 1;
        }

        return max(1, count(array_filter(explode('.', $num), fn($s) => $s !== '')));
    }

    private function estMajuscules(?string $s): bool
    {
        if ($s === null) {
            return false;
        }
        $lettres = preg_replace('/[^\p{L}]/u', '', $s);

        return $lettres !== '' && mb_strtoupper($lettres) === $lettres;
    }
}
