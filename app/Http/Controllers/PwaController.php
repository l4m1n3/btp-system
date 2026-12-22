<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Fichiers de l'application installable (PWA) : manifeste, service worker et script hors-ligne.
 * Le service worker est servi depuis la racine (portée « / ») avec une version calculée à partir
 * des fichiers : chaque déploiement (npm run build, modification des scripts) met à jour les caches.
 */
class PwaController extends Controller
{
    public static function version(): string
    {
        $fichiers = [resource_path('pwa/sw.js'), resource_path('pwa/offline-core.js'), public_path('build/manifest.json'), public_path('offline.html')];

        return substr(md5(implode('|', array_map(fn($f) => is_file($f) ? md5_file($f) : '', $fichiers))), 0, 12);
    }

    public function manifest(): JsonResponse
    {
        $nom = config('btp.entreprise.nom');

        return response()->json([
            'name' => $nom . ' · Gestion interne',
            'short_name' => mb_strimwidth($nom, 0, 12, ''),
            'description' => 'Gestion interne BTP : chantiers, dépenses, pointage, stock.',
            'lang' => 'fr',
            'start_url' => '/?source=pwa',
            'scope' => '/',
            'display' => 'standalone',
            'orientation' => 'any',
            'background_color' => '#102042',
            'theme_color' => '#102042',
            'icons' => [
                ['src' => '/icons/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png'],
                ['src' => '/icons/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png'],
                ['src' => '/icons/icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
            'shortcuts' => [
                ['name' => 'Saisie hors-ligne', 'short_name' => 'Hors-ligne', 'url' => '/terrain', 'icons' => [['src' => '/icons/icon-192.png', 'sizes' => '192x192']]],
            ],
        ], 200, ['Content-Type' => 'application/manifest+json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function serviceWorker(): Response
    {
        $code = str_replace('__VERSION__', self::version(), file_get_contents(resource_path('pwa/sw.js')));

        return response($code, 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Service-Worker-Allowed' => '/',
        ]);
    }

    public function script(): Response
    {
        return response(file_get_contents(resource_path('pwa/offline-core.js')), 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'public, max-age=31536000, immutable', // l'URL contient la version
        ]);
    }
}
