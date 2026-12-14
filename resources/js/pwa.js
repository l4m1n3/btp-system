/*
 * Application installable + hors-ligne (côté page).
 * - enregistre le service worker ;
 * - store Alpine « reseau » : en ligne / hors ligne, saisies en attente, synchronisation ;
 * - synchronise automatiquement au retour du réseau, au chargement et toutes les 2 minutes ;
 * - bloque proprement les actions Livewire impossibles sans connexion.
 */
const O = () => window.BTPOffline;

if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch((e) => console.warn('[PWA] service worker :', e));
    });
}

// Invite d'installation (Android / Chrome / Edge) : bouton « Installer l'application ».
let invitation = null;
window.addEventListener('beforeinstallprompt', (e) => {
    e.preventDefault();
    invitation = e;
    window.Alpine?.store('reseau') && (window.Alpine.store('reseau').installable = true);
});
window.addEventListener('appinstalled', () => {
    invitation = null;
    window.Alpine?.store('reseau') && (window.Alpine.store('reseau').installable = false);
});

document.addEventListener('alpine:init', () => {
    const Alpine = window.Alpine;
    Alpine.store('reseau', {
        enLigne: navigator.onLine,
        attente: 0,
        erreurs: 0,
        enCours: false,
        auth: false,
        derniere: null,
        installable: !!invitation,
        message: null,

        async init() {
            if (!O()) return;
            const moi = document.querySelector('meta[name="btp-user"]')?.content;
            if (moi) {
                const precedent = await O().meta.get('utilisateur_id');
                if (String(precedent) !== moi) { await O().meta.set('csrf', null); await O().meta.set('references', null); }
                await O().meta.set('utilisateur_id', Number(moi));
                const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
                if (csrf) await O().meta.set('csrf', csrf);
                // Toutes les 30 min au plus : garder en cache les pages du menu de l'utilisateur
                // (consultables pendant une coupure) et la saisie hors-ligne.
                const dernier = Number(localStorage.getItem('btp-prechauffe') || 0);
                if (navigator.serviceWorker && navigator.onLine && Date.now() - dernier > 30 * 60 * 1000) {
                    const pages = (document.getElementById('btp-pages')?.dataset.urls || '').split(',').filter(Boolean);
                    navigator.serviceWorker.ready.then((reg) => {
                        reg.active?.postMessage({ type: 'prechauffer', urls: ['/terrain', '/', ...pages.filter((u) => u !== '/terrain' && u !== '/')] });
                        localStorage.setItem('btp-prechauffe', String(Date.now()));
                    }).catch(() => {});
                }
                // Demande au navigateur de ne jamais effacer les données locales (saisies en attente).
                navigator.storage?.persist?.().catch(() => {});
            }
            O().ecouter((m) => {
                if (m.sync === 'debut') this.enCours = true;
                if (m.sync === 'fin') { this.enCours = false; this.annoncer(m.bilan); }
                this.actualiser();
            });
            window.addEventListener('online', () => { this.enLigne = true; this.synchroniser(); });
            window.addEventListener('offline', () => { this.enLigne = false; });
            document.addEventListener('visibilitychange', () => { if (!document.hidden) this.synchroniser(); });
            setInterval(() => this.synchroniser(), 120000);
            await this.actualiser();
            this.synchroniser();
        },
        async actualiser() {
            if (!O()) return;
            const c = await O().compter();
            this.attente = c.total;
            this.erreurs = c.erreurs;
            this.derniere = await O().meta.get('derniere_sync');
        },
        async synchroniser() {
            if (!O() || !navigator.onLine || this.enCours) return;
            const c = await O().compter();
            if (c.total - c.erreurs <= 0) return;
            this.enCours = true;
            try {
                const bilan = await O().synchroniser();
                this.auth = bilan.auth;
            } finally {
                this.enCours = false;
                this.actualiser();
            }
        },
        annoncer(bilan) {
            if (!bilan) return;
            if (bilan.envoyes) this.toast(`${bilan.envoyes} saisie(s) synchronisée(s).`, 'ok');
            if (bilan.erreurs) this.toast(`${bilan.erreurs} saisie(s) refusée(s) : à corriger dans Saisie hors-ligne.`, 'erreur');
            if (bilan.auth) this.toast('Session expirée : reconnectez-vous pour envoyer vos saisies.', 'erreur');
        },
        toast(texte, genre = 'info') {
            this.message = { texte, genre };
            clearTimeout(this._t);
            this._t = setTimeout(() => (this.message = null), 5000);
        },
        async installer() {
            if (!invitation) return;
            invitation.prompt();
            await invitation.userChoice;
            invitation = null;
            this.installable = false;
        },
    });
});

// Actions Livewire sans connexion : on prévient au lieu d'afficher une erreur.
document.addEventListener('livewire:init', () => {
    window.Livewire.hook('request', ({ fail }) => {
        fail(({ status, preventDefault }) => {
            if (!navigator.onLine || status === 0 || status === undefined) {
                preventDefault();
                window.Alpine?.store('reseau')?.toast('Hors connexion : cette action nécessite le réseau. Utilisez « Saisie hors-ligne » (menu Hors connexion).', 'erreur');
            }
        });
    });
});

// Déconnexion : prévenir s'il reste des saisies, puis effacer les pages gardées en cache.
document.addEventListener('submit', async (e) => {
    const form = e.target;
    if (!form.matches('form[data-deconnexion]') || form.dataset.ok) return;
    e.preventDefault();
    if (O()) {
        const c = await O().compter();
        if (c.total > 0 && !confirm(`${c.total} saisie(s) ne sont pas encore synchronisées. Elles restent sur cet appareil et seront envoyées à votre prochaine connexion. Se déconnecter quand même ?`)) return;
        await O().oublierPagesEtSession();
    }
    navigator.serviceWorker?.controller?.postMessage({ type: 'deconnexion' });
    form.dataset.ok = '1';
    form.submit();
}, true);
