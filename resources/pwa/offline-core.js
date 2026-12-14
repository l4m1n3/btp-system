/*
 * BTP — cœur hors-ligne (partagé entre les pages et le service worker).
 * Script classique : expose self.BTPOffline.
 *
 * IndexedDB « btp-offline » :
 *   - outbox     : saisies en attente d'envoi { uuid, type, payload, fichier, statut, erreur, ... }
 *   - historique : dernières saisies synchronisées (50 max)
 *   - meta       : références (listes), jeton CSRF, utilisateur courant, date de dernière synchro
 */
(function (global) {
    'use strict';

    const DB_NOM = 'btp-offline';
    const DB_VERSION = 1;
    const URL_SYNC = '/hors-ligne/sync';
    const URL_CSRF = '/hors-ligne/csrf';
    const URL_REFS = '/hors-ligne/references';
    const canal = typeof BroadcastChannel !== 'undefined' ? new BroadcastChannel('btp-offline') : null;
    let dbPromise = null;
    let syncEnCours = null;

    function ouvrir() {
        if (dbPromise) return dbPromise;
        dbPromise = new Promise((resolve, reject) => {
            const req = indexedDB.open(DB_NOM, DB_VERSION);
            req.onupgradeneeded = () => {
                const db = req.result;
                if (!db.objectStoreNames.contains('outbox')) {
                    const s = db.createObjectStore('outbox', { keyPath: 'uuid' });
                    s.createIndex('cree_le', 'cree_le');
                }
                if (!db.objectStoreNames.contains('historique')) {
                    db.createObjectStore('historique', { keyPath: 'uuid' }).createIndex('synchro_le', 'synchro_le');
                }
                if (!db.objectStoreNames.contains('meta')) db.createObjectStore('meta');
            };
            req.onsuccess = () => resolve(req.result);
            req.onerror = () => { dbPromise = null; reject(req.error); };
        });
        return dbPromise;
    }

    function tx(store, mode, fn) {
        return ouvrir().then((db) => new Promise((resolve, reject) => {
            const t = db.transaction(store, mode);
            const s = t.objectStore(store);
            let resultat;
            Promise.resolve(fn(s)).then((r) => { resultat = r; });
            t.oncomplete = () => resolve(resultat);
            t.onerror = () => reject(t.error);
            t.onabort = () => reject(t.error);
        }));
    }
    const req2p = (r) => new Promise((res, rej) => { r.onsuccess = () => res(r.result); r.onerror = () => rej(r.error); });

    // ---------- meta ----------
    const meta = {
        get: (cle) => tx('meta', 'readonly', (s) => req2p(s.get(cle))),
        set: (cle, valeur) => tx('meta', 'readwrite', (s) => { s.put(valeur, cle); }),
    };

    // ---------- file d'attente ----------
    function uuid() {
        if (global.crypto && crypto.randomUUID) return crypto.randomUUID();
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
            const r = (Math.random() * 16) | 0;
            return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16);
        });
    }

    async function ajouter(element) {
        const utilisateur = await meta.get('utilisateur_id');
        const item = {
            uuid: element.uuid || uuid(),
            type: element.type,
            payload: element.payload,
            fichier: element.fichier || null,
            nom_fichier: element.nom_fichier || null,
            libelle: element.libelle || element.type,
            utilisateur_id: element.utilisateur_id ?? utilisateur ?? null,
            statut: 'en_attente',
            erreur: null,
            tentatives: 0,
            cree_le: element.cree_le || new Date().toISOString(),
            modifie_le: new Date().toISOString(),
        };
        await tx('outbox', 'readwrite', (s) => { s.put(item); });
        notifier();
        demanderSyncArrierePlan();
        return item;
    }

    const lister = () => tx('outbox', 'readonly', (s) => req2p(s.index('cree_le').getAll()));
    const lire = (id) => tx('outbox', 'readonly', (s) => req2p(s.get(id)));
    async function supprimer(id) { await tx('outbox', 'readwrite', (s) => { s.delete(id); }); notifier(); }
    async function maj(id, champs) {
        await tx('outbox', 'readwrite', async (s) => {
            const item = await req2p(s.get(id));
            if (item) s.put({ ...item, ...champs });
        });
        notifier();
    }
    const historique = () => tx('historique', 'readonly', (s) => req2p(s.index('synchro_le').getAll())).then((l) => l.reverse());

    async function archiver(item, reponse) {
        await tx('historique', 'readwrite', async (s) => {
            s.put({ uuid: item.uuid, type: item.type, libelle: item.libelle, cree_le: item.cree_le,
                synchro_le: new Date().toISOString(), message: reponse && reponse.message || 'Synchronisé.' });
            const tous = await req2p(s.index('synchro_le').getAll());
            if (tous.length > 50) tous.slice(0, tous.length - 50).forEach((h) => s.delete(h.uuid));
        });
        await tx('outbox', 'readwrite', (s) => { s.delete(item.uuid); });
    }

    async function compter() {
        const [items, moi] = await Promise.all([lister(), meta.get('utilisateur_id')]);
        const miens = items.filter((i) => !moi || i.utilisateur_id === moi);
        return {
            total: miens.length,
            erreurs: miens.filter((i) => i.statut === 'erreur' || i.statut === 'conflit').length,
            autres: items.length - miens.length,
        };
    }

    // ---------- notifications entre onglets / service worker ----------
    function notifier(detail) {
        const msg = { type: 'outbox-change', ...(detail || {}) };
        if (canal) canal.postMessage(msg);
        if (typeof document !== 'undefined') document.dispatchEvent(new CustomEvent('btp:outbox', { detail: msg }));
    }
    function ecouter(fn) {
        if (canal) canal.addEventListener('message', (e) => fn(e.data));
        if (typeof document !== 'undefined') document.addEventListener('btp:outbox', (e) => fn(e.detail));
    }

    function demanderSyncArrierePlan() {
        if (typeof navigator === 'undefined' || !navigator.serviceWorker) return;
        navigator.serviceWorker.ready.then((reg) => reg.sync && reg.sync.register('btp-sync')).catch(() => {});
    }

    // ---------- réseau ----------
    async function jetonCsrf(forcer) {
        let jeton = forcer ? null : await meta.get('csrf');
        if (!jeton) {
            const r = await fetch(URL_CSRF, { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            if (r.status === 401) throw Object.assign(new Error('auth'), { auth: true });
            if (!r.ok) throw new Error('csrf ' + r.status);
            const json = await r.json();
            jeton = json.csrf;
            await meta.set('csrf', jeton);
            await meta.set('utilisateur_id', json.utilisateur_id);
        }
        return jeton;
    }

    async function envoyer(item, jeton) {
        const fd = new FormData();
        fd.append('uuid', item.uuid);
        fd.append('type', item.type);
        fd.append('payload', JSON.stringify(item.payload));
        fd.append('saisi_le', item.cree_le);
        if (item.fichier) fd.append('justificatif', item.fichier, item.nom_fichier || 'justificatif.jpg');
        return fetch(URL_SYNC, {
            method: 'POST', body: fd, credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': jeton },
        });
    }

    function messageErreur(json) {
        if (!json) return 'Erreur inconnue.';
        if (json.errors) return Object.values(json.errors).flat().join(' ');
        return json.message || 'Erreur inconnue.';
    }

    /**
     * Envoie toutes les saisies en attente de l'utilisateur courant, dans l'ordre de saisie.
     * Renvoie { envoyes, erreurs, restant, auth, horsLigne }.
     */
    function synchroniser() {
        if (syncEnCours) return syncEnCours;
        const executer = async () => {
            const bilan = { envoyes: 0, erreurs: 0, restant: 0, auth: false, horsLigne: false };
            if (typeof navigator !== 'undefined' && navigator.onLine === false) { bilan.horsLigne = true; return bilan; }
            let jeton;
            try { jeton = await jetonCsrf(false); } catch (e) {
                if (e.auth) bilan.auth = true; else bilan.horsLigne = true;
                return bilan;
            }
            const moi = await meta.get('utilisateur_id');
            const items = (await lister()).filter((i) => i.statut === 'en_attente' && (!moi || !i.utilisateur_id || i.utilisateur_id === moi));
            notifier({ sync: 'debut', nombre: items.length });

            for (let n = 0; n < items.length; n++) {
                const item = items[n];
                let r;
                try {
                    r = await envoyer(item, jeton);
                    if (r.status === 419) { jeton = await jetonCsrf(true); r = await envoyer(item, jeton); }
                } catch (e) {
                    if (e.auth) { bilan.auth = true; } else { bilan.horsLigne = true; }
                    await maj(item.uuid, { tentatives: item.tentatives + 1 });
                    bilan.restant = items.length - n;
                    break;
                }
                let json = null;
                try { json = await r.json(); } catch (e) { /* réponse non JSON */ }

                if (r.ok) {
                    await archiver(item, json);
                    bilan.envoyes++;
                } else if (r.status === 401) {
                    bilan.auth = true; bilan.restant = items.length - n; break;
                } else if (r.status === 409 && json && json.conflit) {
                    await maj(item.uuid, { statut: 'conflit', erreur: messageErreur(json), conflit: json.conflit });
                    bilan.erreurs++;
                } else if (r.status === 422 || r.status === 403 || r.status === 404 || r.status === 409 || r.status === 413) {
                    await maj(item.uuid, { statut: 'erreur', erreur: r.status === 403 ? "Action non autorisée pour votre compte." : r.status === 413 ? 'Fichier trop volumineux.' : messageErreur(json) });
                    bilan.erreurs++;
                } else {
                    // 5xx, 419 persistant, maintenance… : on réessaiera plus tard.
                    await maj(item.uuid, { tentatives: item.tentatives + 1 });
                    bilan.restant = items.length - n; break;
                }
                notifier({ sync: 'progression', fait: n + 1, nombre: items.length });
            }
            await meta.set('derniere_sync', new Date().toISOString());
            notifier({ sync: 'fin', bilan });
            return bilan;
        };
        const verrou = typeof navigator !== 'undefined' && navigator.locks
            ? navigator.locks.request('btp-sync', executer)
            : executer();
        syncEnCours = verrou.finally(() => { syncEnCours = null; });
        return syncEnCours;
    }

    /** Télécharge les listes (chantiers, tâches, employés, articles…) pour l'usage hors-ligne. */
    async function rafraichirReferences() {
        const r = await fetch(URL_REFS, { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
        if (!r.ok) throw Object.assign(new Error('refs ' + r.status), { auth: r.status === 401 });
        const refs = await r.json();
        await meta.set('references', refs);
        await meta.set('csrf', refs.csrf);
        await meta.set('utilisateur_id', refs.utilisateur.id);
        notifier({ references: true });
        return refs;
    }

    async function oublierPagesEtSession() {
        await meta.set('csrf', null);
        await meta.set('references', null);
    }

    global.BTPOffline = {
        ouvrir, meta, uuid, ajouter, lister, lire, supprimer, maj, historique, compter,
        synchroniser, rafraichirReferences, ecouter, notifier, oublierPagesEtSession, demanderSyncArrierePlan,
    };
})(typeof self !== 'undefined' ? self : window);
