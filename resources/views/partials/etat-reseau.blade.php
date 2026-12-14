{{-- Bandeau d'état : hors connexion, saisies en attente, synchronisation, installation --}}
<div x-data x-cloak class="sticky top-14 z-10 lg:top-0">
    <div x-show="!$store.reseau.enLigne" class="flex items-center justify-center gap-2 bg-amber-500 px-4 py-1.5 text-center text-xs font-medium text-amber-950">
        <span class="size-2 rounded-full bg-amber-900"></span>
        Hors connexion — pages en lecture seule. Vos saisies sont gardées sur l'appareil.
        <a href="{{ route('terrain') }}" class="underline">Saisie hors-ligne</a>
    </div>
    <div x-show="$store.reseau.enLigne && ($store.reseau.attente > 0 || $store.reseau.enCours)"
         class="flex items-center justify-center gap-2 bg-brand-50 px-4 py-1.5 text-xs text-brand-700">
        <svg x-show="$store.reseau.enCours" class="size-3.5 animate-spin" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-25"/><path d="M22 12a10 10 0 0 0-10-10" stroke="currentColor" stroke-width="3"/></svg>
        <span x-text="$store.reseau.enCours ? 'Synchronisation en cours…' : $store.reseau.attente + ' saisie(s) en attente d\'envoi'"></span>
        <span x-show="$store.reseau.erreurs > 0" class="font-semibold text-red-600" x-text="'· ' + $store.reseau.erreurs + ' à corriger'"></span>
        <a href="{{ route('terrain') }}#attente" class="font-medium underline">Voir</a>
    </div>
    <div x-show="$store.reseau.auth" class="bg-red-600 px-4 py-1.5 text-center text-xs text-white">
        Session expirée : <a href="{{ route('login') }}" class="font-semibold underline">reconnectez-vous</a> pour envoyer vos saisies (elles sont conservées).
    </div>
    <div x-show="$store.reseau.installable" class="flex items-center justify-center gap-3 bg-navy-800 px-4 py-1.5 text-xs text-white">
        Installez l'application sur cet appareil pour l'utiliser sans connexion.
        <button type="button" x-on:click="$store.reseau.installer()" class="rounded bg-brand-600 px-2 py-0.5 font-semibold">Installer</button>
    </div>
</div>
