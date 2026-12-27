<?php

namespace App\Support;

/** Écrit un montant entier en toutes lettres (« Trente millions sept cent deux mille Francs CFA »). */
class MontantEnLettres
{
    private const UNITES = [
        'zéro', 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf', 'dix', 'onze', 'douze', 'treize',
        'quatorze', 'quinze', 'seize', 'dix-sept', 'dix-huit', 'dix-neuf',
    ];

    private const DIZAINES = [2 => 'vingt', 3 => 'trente', 4 => 'quarante', 5 => 'cinquante', 6 => 'soixante', 8 => 'quatre-vingt'];

    public static function fcfa(float|int|string|null $montant): string
    {
        $n = (int) round((float) $montant);
        $texte = self::nombre($n);
        // « un million de francs », mais « un million deux cents francs ».
        $de = $n !== 0 && $n % 1_000_000 === 0 ? ' de' : '';

        return mb_strtoupper(mb_substr($texte, 0, 1)).mb_substr($texte, 1).$de.' '.(abs($n) < 2 ? 'Franc' : 'Francs').' CFA';
    }

    public static function nombre(int $n): string
    {
        if ($n < 0) {
            return 'moins '.self::nombre(-$n);
        }
        if ($n === 0) {
            return self::UNITES[0];
        }
        $mots = [];
        foreach ([1_000_000_000 => 'milliard', 1_000_000 => 'million'] as $valeur => $nom) {
            if ($q = intdiv($n, $valeur)) {
                $mots[] = self::nombre($q).' '.$nom.($q > 1 ? 's' : '');
                $n %= $valeur;
            }
        }
        if ($q = intdiv($n, 1000)) {
            // « mille » est invariable et « cent » / « vingt » ne prennent pas de s devant lui.
            $mots[] = $q === 1 ? 'mille' : self::centaines($q, false).' mille';
            $n %= 1000;
        }
        if ($n > 0) {
            $mots[] = self::centaines($n, true);
        }

        return implode(' ', $mots);
    }

    private static function centaines(int $n, bool $final): string
    {
        $c = intdiv($n, 100);
        $r = $n % 100;
        $mots = [];
        if ($c > 0) {
            $mots[] = ($c > 1 ? self::UNITES[$c].' ' : '').'cent'.($c > 1 && $r === 0 && $final ? 's' : '');
        }
        if ($r > 0) {
            $mots[] = self::dizaines($r, $final);
        }

        return implode(' ', $mots);
    }

    private static function dizaines(int $n, bool $final): string
    {
        if ($n < 20) {
            return self::UNITES[$n];
        }
        $d = intdiv($n, 10);
        $u = $n % 10;
        if ($d === 7 || $d === 9) { // soixante-dix, quatre-vingt-dix
            $d--;
            $u += 10;
        }
        $base = self::DIZAINES[$d];
        if ($u === 0) {
            return $base.($d === 8 && $final ? 's' : '');
        }

        return $base.(($u === 1 || $u === 11) && $d !== 8 ? ' et ' : '-').self::UNITES[$u];
    }
}
