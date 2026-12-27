/*
 * Saisie terrain : formulaires utilisables sans connexion.
 * Chaque saisie est enregistrée dans IndexedDB (BTPOffline) puis envoyée dès que possible.
 */
const O = () => window.BTPOffline;
const aujourdhui = () => {
    const d = new Date();
    return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
};
const fmtDate = (iso) => (iso ? new Date(iso).toLocaleString('fr-FR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : '');

/** Réduit une photo (max 1600 px, JPEG 80 %) pour rester sous la limite de 5 Mo et économiser le réseau. */
async function compresserImage(fichier) {
    if (!fichier || !fichier.type.startsWith('image/')) return fichier;
    try {
        const bitmap = await createImageBitmap(fichier);
        const echelle = Math.min(1, 1600 / Math.max(bitmap.width, bitmap.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(bitmap.width * echelle);
        canvas.height = Math.round(bitmap.height * echelle);
        canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise((r) => canvas.toBlob(r, 'image/jpeg', 0.8));
        return blob && blob.size < fichier.size ? blob : fichier;
    } catch (e) {
        return fichier;
    }
}

const vides = {
    journal: () => ({ chantier_id: '', date_rapport: aujourdhui(), meteo: '', observations: '', incidents: '', lignes: [] }),
    pointage: () => ({ chantier_id: '', date: aujourdhui(), pointages: [] }),
    depense: () => ({ portee: 'chantier', chantier_id: '', tache_id: '', categorie_id: '', fournisseur_id: '', date_depense: aujourdhui(), libelle: '', montant: '', mode_paiement: 'especes', reference_piece: '' }),
    avancement: () => ({ chantier_id: '', tache_id: '', avancement: '' }),
    sortie_stock: () => ({ chantier_id: '', article_id: '', quantite: '', date_mouvement: aujourdhui(), reference: '', observation: '' }),
    entree_stock: () => ({ article_id: '', quantite: '', prix_unitaire: '', fournisseur_id: '', creer_achat: true, date_mouvement: aujourdhui(), reference: '', observation: '' }),
    inventaire: () => ({ article_id: '', sens: 'manquant', quantite: '', date_mouvement: aujourdhui(), reference: '', observation: '' }),
    materiel_etat: () => ({ materiel_id: '', etat: 'en_panne' }),
    materiel_affectation: () => ({ materiel_id: '', chantier_id: '', date_debut: aujourdhui() }),
    maintenance: () => ({ materiel_id: '', date_maintenance: aujourdhui(), type: 'corrective', description: '', cout: 0, etat_apres: '', creer_depense: true }),
    conge: () => ({ employe_id: '', type: 'conge_annuel', date_debut: aujourdhui(), date_fin: aujourdhui(), motif: '', approuver: false }),
    avance: () => ({ employe_id: '', date_avance: aujourdhui(), montant: '', motif: '', periode_retenue: aujourdhui().slice(0, 7) }),
};
const SIEGE = 'siege';

export const TITRES = {
    journal: 'Journal de chantier',
    pointage: 'Pointage',
    depense: 'Dépense',
    avancement: 'Avancement',
    sortie_stock: 'Sortie de stock',
    entree_stock: 'Entrée en stock (achat)',
    inventaire: "Ajustement d'inventaire",
    materiel_etat: 'État du matériel',
    materiel_affectation: 'Affectation du matériel',
    maintenance: 'Maintenance du matériel',
    conge: 'Congé / absence',
    avance: 'Avance sur salaire',
    depense_decision: 'Validation de dépense',
    conge_decision: 'Décision de congé',
};

document.addEventListener('alpine:init', () => {
    window.Alpine.data('terrain', () => ({
        refs: null,
        chargement: true,
        erreurRefs: null,
        onglet: location.hash === '#attente' ? 'attente' : 'saisir',
        form: null,          // type de formulaire ouvert
        f: {},               // données du formulaire
        edition: null,       // uuid de la saisie modifiée
        fichier: null,
        apercu: null,
        erreurs: {},
        items: [],
        historique: [],
        titres: TITRES,
        brouillonRestaure: null,
        aujourdhui: aujourdhui(),
        filtre: '',

        async init() {
            if (!O()) { this.erreurRefs = 'Le stockage local est indisponible sur ce navigateur.'; this.chargement = false; return; }
            this.refs = await O().meta.get('references');
            await this.recharger();
            O().ecouter(() => this.recharger());
            if (navigator.onLine) await this.majReferences();
            this.chargement = false;
            await this.restaurerBrouillon();
            // Brouillon enregistré en continu : une coupure de courant ne fait pas perdre la saisie en cours.
            let minuterie;
            this.$watch('f', () => {
                clearTimeout(minuterie);
                minuterie = setTimeout(() => this.form && O().meta.set('brouillon', { form: this.form, f: JSON.parse(JSON.stringify(this.f)), edition: this.edition, le: new Date().toISOString() }), 500);
            });
            O().ecouter((m) => { if (m.sync === 'fin' && m.bilan?.envoyes && navigator.onLine) this.majReferences(); });
            window.addEventListener('online', () => this.majReferences());
            window.addEventListener('hashchange', () => { if (location.hash === '#attente') this.onglet = 'attente'; });
        },
        async majReferences() {
            try {
                this.refs = await O().rafraichirReferences();
                this.erreurRefs = null;
            } catch (e) {
                if (!this.refs) this.erreurRefs = e.auth ? 'Connectez-vous une première fois avec le réseau.' : 'Listes non téléchargées : connectez-vous au réseau une première fois.';
            }
        },
        async restaurerBrouillon() {
            const b = await O().meta.get('brouillon');
            if (!b || !b.form || this.form) return;
            this.onglet = 'saisir';
            this.ouvrir(b.form, b.f, b.edition, true);
            this.brouillonRestaure = b.le;
        },
        oublierBrouillon() { this.brouillonRestaure = null; return O().meta.set('brouillon', null); },
        async recharger() {
            const moi = await O().meta.get('utilisateur_id');
            this.items = (await O().lister()).filter((i) => !moi || !i.utilisateur_id || i.utilisateur_id === moi);
            this.historique = (await O().historique()).slice(0, 30);
        },

        // ----- droits et listes -----
        peut(droit) { return !!this.refs && this.refs.utilisateur.droits.includes(droit); },
        get actions() {
            if (!this.refs) return [];
            const r = this.refs;
            const a = [];
            if (this.peut('chantiers.suivi') && this.chantiersSuivi.length) a.push(['journal', 'Rapport journalier, travaux réalisés, incidents', 'Chantier'], ['avancement', "Avancement d'une tâche du planning", 'Chantier']);
            if (this.peut('pointage.saisir') && this.chantiersPointage.length) a.push(['pointage', 'Présences et heures supplémentaires', 'Personnel']);
            if (this.peut('rh.manage') && (r.employes || []).length) a.push(['conge', 'Congé, maladie, permission, absence', 'Personnel'], ['avance', 'Avance retenue sur la paie', 'Personnel']);
            if (this.peut('depenses.create')) a.push(['depense', this.peut('depenses.interne') ? 'Dépense de chantier ou frais généraux, avec justificatif' : 'Dépense avec photo du justificatif', 'Finances']);
            if ((this.peut('stock.sortie') || this.peut('logistique.manage')) && r.articles.length && r.chantiers.length) a.push(['sortie_stock', 'Matériaux sortis du stock vers un chantier', 'Stock']);
            if (this.peut('logistique.manage') && r.articles.length) a.push(['entree_stock', 'Réception de matériaux (prix, fournisseur)', 'Stock'], ['inventaire', 'Écart constaté au comptage', 'Stock']);
            if (this.peut('logistique.manage') && (r.materiels || []).length) a.push(['materiel_etat', 'Panne, réparation, hors service', 'Matériel'], ['materiel_affectation', 'Envoi sur un chantier ou retour au parc', 'Matériel'], ['maintenance', 'Entretien ou réparation (coût en dépense)', 'Matériel']);
            return a;
        },
        get chantiersPointage() {
            if (!this.refs) return [];
            const l = [...this.refs.chantiers];
            if (this.refs.utilisateur.siege) l.unshift({ id: SIEGE, code: 'SIÈGE', nom: 'Siège / non affectés', taches: [], employes: this.refs.employes_siege || [] });
            return l;
        },
        listeChantiers() {
            if (this.form === 'journal' || this.form === 'avancement') return this.chantiersSuivi;
            if (this.form === 'pointage') return this.chantiersPointage;
            return this.refs?.chantiers || [];
        },
        get afficherChantier() {
            return ['journal', 'avancement', 'pointage', 'sortie_stock'].includes(this.form) || (this.form === 'depense' && this.f.portee === 'chantier');
        },
        // Décisions déjà prises sur cet appareil (en attente d'envoi) : on les masque des listes.
        idsDecides(type, cle) { return new Set(this.items.filter((i) => i.type === type).map((i) => i.payload[cle])); },
        get depensesAValider() {
            const faits = this.idsDecides('depense_decision', 'depense_id');
            return (this.refs?.depenses_a_valider || []).filter((d) => !faits.has(d.id) && (!this.filtre || (d.libelle + ' ' + d.chantier + ' ' + (d.auteur || '')).toLowerCase().includes(this.filtre.toLowerCase())));
        },
        get congesEnAttente() {
            const faits = this.idsDecides('conge_decision', 'conge_id');
            return (this.refs?.conges_en_attente || []).filter((c) => !faits.has(c.id));
        },
        materiel(id) { return this.refs?.materiels?.find((m) => m.id === Number(id)) || null; },
        employeRh(id) { return this.refs?.employes?.find((e) => e.id === Number(id)) || null; },
        fmtMontant: (n) => Number(n || 0).toLocaleString('fr-FR') + ' F',
        get chantiersSuivi() { return this.refs ? this.refs.chantiers.filter((c) => this.refs.utilisateur.suivi.includes(c.id)) : []; },
        chantier(id) {
            if (id === SIEGE) return this.chantiersPointage.find((c) => c.id === SIEGE) || null;
            return this.refs?.chantiers.find((c) => c.id === Number(id)) || null;
        },
        get taches() { return this.chantier(this.f.chantier_id)?.taches || []; },
        get categories() { return (this.refs?.categories || []).filter((c) => c.portee === this.f.portee); },
        article(id) { return this.refs?.articles.find((a) => a.id === Number(id)) || null; },
        tache(id) { return this.taches.find((t) => t.id === Number(id)) || null; },
        get enAttente() { return this.items.filter((i) => i.statut === 'en_attente').length; },
        get aCorriger() { return this.items.filter((i) => i.statut !== 'en_attente').length; },
        fmtDate,

        // ----- formulaires -----
        ouvrir(type, donnees = null, uuid = null, brouillon = false) {
            if (!brouillon) this.oublierBrouillon();
            this.form = type;
            this.f = donnees ? JSON.parse(JSON.stringify(donnees)) : vides[type]();
            this.edition = uuid;
            this.erreurs = {};
            this.fichier = null;
            this.apercu = null;
            if (!donnees && 'chantier_id' in this.f && type !== 'materiel_affectation') {
                const liste = this.listeChantiers();
                if (liste.length === 1) this.f.chantier_id = liste[0].id;
            }
            if (!donnees) {
                if (type === 'pointage') this.preparerPointage();
                if (type === 'journal') this.ajouterLigne('travaux');
            }
            window.scrollTo({ top: 0, behavior: 'smooth' });
        },
        fermer() { this.form = null; this.edition = null; this.f = {}; this.fichier = null; this.apercu = null; this.oublierBrouillon(); },

        preparerPointage() {
            const c = this.chantier(this.f.chantier_id);
            const existants = Object.fromEntries((this.f.pointages || []).map((p) => [p.employe_id, p]));
            this.f.pointages = (c?.employes || []).map((e) => existants[e.id] || ({ employe_id: e.id, present: true, heures_sup: 0, observation: '' }));
        },
        employe(id) { return this.chantier(this.f.chantier_id)?.employes.find((e) => e.id === id); },
        toutPresent(v) { this.f.pointages.forEach((p) => { p.present = v; if (!v) p.heures_sup = 0; }); },

        ajouterLigne(type = 'travaux') { this.f.lignes.push({ type, designation: '', quantite: '', unite: '', tache_id: '', avancement: '' }); },

        async choisirFichier(e) {
            const brut = e.target.files[0];
            if (!brut) return;
            this.fichier = await compresserImage(brut);
            this.fichier.nomOrigine = brut.name;
            if (this.apercu) URL.revokeObjectURL(this.apercu);
            this.apercu = this.fichier.type?.startsWith('image/') ? URL.createObjectURL(this.fichier) : null;
            if (this.fichier.size > 5 * 1024 * 1024) this.erreurs.justificatif = 'Fichier trop lourd (5 Mo maximum).';
            else delete this.erreurs.justificatif;
        },

        verifier() {
            const e = {};
            const f = this.f;
            const requis = (champ, msg) => { if (f[champ] === '' || f[champ] === null || f[champ] === undefined) e[champ] = msg || 'Obligatoire.'; };
            if (this.afficherChantier) requis('chantier_id', 'Choisissez un chantier.');
            if (['entree_stock', 'inventaire'].includes(this.form)) {
                requis('article_id', 'Choisissez un article.'); requis('date_mouvement');
                if (!(Number(f.quantite) > 0)) e.quantite = 'Quantité invalide.';
                if (this.form === 'entree_stock' && (f.prix_unitaire === '' || Number(f.prix_unitaire) < 0)) e.prix_unitaire = 'Prix obligatoire.';
            }
            if (['materiel_etat', 'materiel_affectation', 'maintenance'].includes(this.form)) requis('materiel_id', 'Choisissez un matériel.');
            if (this.form === 'materiel_affectation') {
                requis('date_debut');
                const m = this.materiel(f.materiel_id);
                if (m && f.chantier_id && ['en_panne', 'hors_service', 'en_maintenance'].includes(m.etat)) e.chantier_id = "Ce matériel n'est pas en état d'être affecté.";
            }
            if (this.form === 'maintenance') { requis('description'); if (f.cout === '' || Number(f.cout) < 0) e.cout = 'Coût invalide.'; }
            if (this.form === 'conge') { requis('employe_id', 'Choisissez un employé.'); if (f.date_fin < f.date_debut) e.date_fin = 'La fin est avant le début.'; }
            if (this.form === 'avance') { requis('employe_id', 'Choisissez un employé.'); requis('periode_retenue'); if (!(Number(f.montant) >= 1)) e.montant = 'Montant invalide.'; }
            if (this.form === 'journal') {
                requis('date_rapport');
                f.lignes.forEach((l, i) => { if (!l.designation.trim()) e['ligne' + i] = 'Désignation obligatoire.'; });
            }
            if (this.form === 'pointage') { requis('date'); if (!f.pointages.length) e.pointages = 'Aucun employé affecté à ce chantier.'; }
            if (this.form === 'depense') {
                ['categorie_id', 'date_depense', 'libelle', 'montant', 'mode_paiement'].forEach((c) => requis(c));
                if (f.montant !== '' && Number(f.montant) < 1) e.montant = 'Montant invalide.';
            }
            if (this.form === 'avancement') {
                requis('tache_id', 'Choisissez une tâche.');
                if (f.avancement === '' || f.avancement < 0 || f.avancement > 100) e.avancement = 'Entre 0 et 100.';
            }
            if (this.form === 'sortie_stock') {
                requis('article_id', 'Choisissez un article.');
                if (!(Number(f.quantite) > 0)) e.quantite = 'Quantité invalide.';
                const a = this.article(f.article_id);
                if (a && Number(f.quantite) > Number(a.stock_actuel)) e.quantite = `Stock connu : ${a.stock_actuel} ${a.unite} (le serveur vérifiera).`;
            }
            if ([f.date_rapport, f.date, f.date_depense, f.date_mouvement, f.date_avance, f.date_maintenance].some((d) => d && d > aujourdhui())) e.date = 'La date ne peut pas être dans le futur.';
            this.erreurs = { ...e, ...(this.erreurs.justificatif ? { justificatif: this.erreurs.justificatif } : {}) };
            // Le stock connu peut être ancien : simple avertissement, pas bloquant.
            return Object.keys(this.erreurs).filter((k) => !(k === 'quantite' && this.erreurs.quantite.startsWith('Stock connu'))).length === 0;
        },

        libelle() {
            const f = this.f;
            const c = this.chantier(f.chantier_id);
            const chez = c ? ` — ${c.nom}` : '';
            switch (this.form) {
                case 'journal': return `Journal du ${f.date_rapport.split('-').reverse().join('/')}${chez}`;
                case 'pointage': return `Pointage du ${f.date.split('-').reverse().join('/')} (${f.pointages.filter((p) => p.present).length}/${f.pointages.length} présents)${chez}`;
                case 'depense': return `${f.libelle} — ${Number(f.montant).toLocaleString('fr-FR')} F${chez}`;
                case 'avancement': return `${this.tache(f.tache_id)?.libelle || 'Tâche'} → ${f.avancement} %${chez}`;
                case 'sortie_stock': { const a = this.article(f.article_id); return `Sortie ${f.quantite} ${a?.unite || ''} ${a?.designation || ''}${chez}`; }
                case 'entree_stock': { const a = this.article(f.article_id); return `Entrée ${f.quantite} ${a?.unite || ''} ${a?.designation || ''} à ${this.fmtMontant(f.prix_unitaire)}`; }
                case 'inventaire': { const a = this.article(f.article_id); return `Inventaire ${f.sens === 'manquant' ? '−' : '+'}${f.quantite} ${a?.unite || ''} ${a?.designation || ''}`; }
                case 'materiel_etat': return `${this.materiel(f.materiel_id)?.code} → ${this.refs.etats_materiel[f.etat]}`;
                case 'materiel_affectation': return `${this.materiel(f.materiel_id)?.code} → ${c ? c.nom : 'retour au parc'}`;
                case 'maintenance': return `Maintenance ${this.materiel(f.materiel_id)?.code} : ${f.description}`;
                case 'conge': return `${this.refs.types_conge[f.type]} — ${this.employeRh(f.employe_id)?.nom} du ${f.date_debut.split('-').reverse().join('/')} au ${f.date_fin.split('-').reverse().join('/')}`;
                case 'avance': return `Avance ${this.fmtMontant(f.montant)} — ${this.employeRh(f.employe_id)?.nom} (retenue ${f.periode_retenue})`;
            }
            return this.titres[this.form];
        },

        payload() {
            const f = JSON.parse(JSON.stringify(this.f));
            const num = (v) => (v === '' || v === null ? null : Number(v));
            ['chantier_id', 'tache_id', 'categorie_id', 'fournisseur_id', 'article_id', 'materiel_id', 'employe_id'].forEach((k) => { if (k in f && f[k] !== SIEGE) f[k] = num(f[k]); });
            if (this.form === 'inventaire') { f.quantite = (f.sens === 'manquant' ? -1 : 1) * Math.abs(Number(f.quantite)); delete f.sens; }
            if (['entree_stock', 'sortie_stock'].includes(this.form)) { f.quantite = Number(f.quantite); }
            if (this.form === 'entree_stock') f.prix_unitaire = Number(f.prix_unitaire);
            if (this.form === 'maintenance') { f.cout = Number(f.cout); f.etat_apres = f.etat_apres || null; }
            if (this.form === 'avance') f.montant = Number(f.montant);
            if (this.form === 'depense' && f.portee === 'interne') { f.chantier_id = null; f.tache_id = null; }
            if (this.form === 'journal') f.lignes = f.lignes.map((l) => ({ ...l, tache_id: num(l.tache_id), quantite: num(l.quantite), avancement: l.type === 'travaux' ? num(l.avancement) : null }));
            if (this.form === 'pointage') f.pointages = f.pointages.map((p) => ({ ...p, heures_sup: p.present ? Number(p.heures_sup || 0) : 0 }));
            if (this.form === 'avancement') f.avancement = Number(f.avancement);
            return f;
        },

        async enregistrer() {
            if (!this.verifier()) return;
            const ancien = this.edition ? await O().lire(this.edition) : null;
            await O().ajouter({
                uuid: this.edition || undefined,
                type: this.form,
                payload: this.payload(),
                libelle: this.libelle(),
                fichier: this.fichier || ancien?.fichier || null,
                nom_fichier: this.fichier ? (this.fichier.type === 'image/jpeg' ? 'justificatif.jpg' : this.fichier.nomOrigine) : ancien?.nom_fichier || null,
                cree_le: ancien?.cree_le,
            });
            const etait = this.titres[this.form];
            this.fermer();
            await this.oublierBrouillon();
            this.onglet = 'attente';
            Alpine.store('reseau').toast(navigator.onLine ? `${etait} enregistré, envoi en cours…` : `${etait} enregistré sur l'appareil. Il sera envoyé au retour du réseau.`, 'ok');
            Alpine.store('reseau').actualiser();
            Alpine.store('reseau').synchroniser();
        },

        // ----- décisions (validation des dépenses, congés) -----
        async decider(type, payload, libelle) {
            await O().ajouter({ type, payload, libelle });
            Alpine.store('reseau').toast(navigator.onLine ? 'Décision enregistrée, envoi en cours…' : "Décision enregistrée sur l'appareil.", 'ok');
            Alpine.store('reseau').actualiser();
            Alpine.store('reseau').synchroniser();
        },
        validerDepense(d) { return this.decider('depense_decision', { depense_id: d.id, decision: 'valider' }, `Validation : ${d.libelle} — ${this.fmtMontant(d.montant)}`); },
        rejeterDepense(d) {
            const motif = prompt(`Motif du rejet de « ${d.libelle} » :`);
            if (!motif || !motif.trim()) return;
            return this.decider('depense_decision', { depense_id: d.id, decision: 'rejeter', motif: motif.trim() }, `Rejet : ${d.libelle} — ${this.fmtMontant(d.montant)}`);
        },
        async validerTout() {
            const liste = this.depensesAValider;
            if (!liste.length || !confirm(`Valider les ${liste.length} dépense(s) affichée(s) ?`)) return;
            for (const d of liste) await O().ajouter({ type: 'depense_decision', payload: { depense_id: d.id, decision: 'valider' }, libelle: `Validation : ${d.libelle} — ${this.fmtMontant(d.montant)}` });
            Alpine.store('reseau').actualiser();
            Alpine.store('reseau').synchroniser();
        },
        deciderConge(c, approuve) { return this.decider('conge_decision', { conge_id: c.id, approuve }, `${approuve ? 'Approbation' : 'Refus'} : ${c.type} — ${c.employe}`); },

        // ----- file d'attente -----
        modifier(item) {
            if (item.type.endsWith('_decision')) return;
            const donnees = { ...item.payload };
            if (item.type === 'inventaire') { donnees.sens = donnees.quantite < 0 ? 'manquant' : 'surplus'; donnees.quantite = Math.abs(donnees.quantite); }
            this.onglet = 'saisir';
            this.ouvrir(item.type, donnees, item.uuid);
        },
        async reessayer(item) {
            await O().maj(item.uuid, { statut: 'en_attente', erreur: null });
            Alpine.store('reseau').synchroniser();
        },
        async remplacer(item) {
            await O().maj(item.uuid, { statut: 'en_attente', erreur: null, payload: { ...item.payload, remplacer: true } });
            Alpine.store('reseau').synchroniser();
        },
        async supprimer(item) {
            if (!confirm(`Supprimer définitivement cette saisie non envoyée ?\n\n${item.libelle}`)) return;
            await O().supprimer(item.uuid);
            Alpine.store('reseau').actualiser();
        },
        synchroniserMaintenant() { Alpine.store('reseau').synchroniser(); },
    }));
});
