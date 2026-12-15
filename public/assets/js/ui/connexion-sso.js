/*
 * Sonde SSO Windows (Kerberos/SPNEGO) sur l'écran de connexion.
 *
 * La route /connexion/sso est protégée par Apache mod_auth_gssapi. Si le navigateur possède un
 * ticket Kerberos pour HTTP/<nom-dns-de-la-ged>, Apache le négocie et la GED ouvre la session :
 * la réponse JSON porte alors la destination. Si le navigateur n'offre pas de ticket, Apache
 * répond 401 : la sonde l'ignore et le formulaire reste affiché, sans erreur visible.
 */
(function () {
    'use strict';

    var zone = document.querySelector('[data-testid="connexion-mode-secours"]');
    if (typeof window.fetch !== 'function') {
        return;
    }

    window.fetch('/connexion/sso', {
        method: 'GET',
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' }
    }).then(function (reponse) {
        if (!reponse || reponse.status === 204 || reponse.status === 401) {
            return null;
        }
        return reponse.json().catch(function () { return null; });
    }).then(function (donnees) {
        if (!donnees || typeof donnees !== 'object') {
            return;
        }
        if (donnees.ok === true && typeof donnees.destination === 'string'
            && donnees.destination.charAt(0) === '/') {
            window.location.assign(donnees.destination);
            return;
        }
        if (donnees.mode_secours === true && zone) {
            zone.hidden = false;
        }
    }).catch(function () {
        // Annuaire ou module indisponible : le formulaire de connexion reste utilisable.
    });
}());
