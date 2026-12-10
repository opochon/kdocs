//! Parcours de bout en bout du socle : ce que les trois binaires composent.

use kdocs_core::contenu::EmpreinteContenu;
use kdocs_core::delta::{self, Decision};
use kdocs_core::empreinte::Empreinte;
use kdocs_core::lien::{self, ErreurLien};
use kdocs_core::purge::{self, Motif};
use kdocs_core::revocation::{self, EtatCache};
use kdocs_core::rolling::{self, Politique};
use kdocs_core::version::{Nature, Version};

#[test]
fn ouverture_puis_versions_puis_purge() {
    let ouverture = lien::analyser("kdocs://ouvrir/42").expect("lien valide");
    assert_eq!(ouverture.document, 42);

    let premiere = EmpreinteContenu::calculer_octets(None, b"etat 1");
    assert_eq!(delta::decider(None, &premiere), Decision::Creer);

    // L'auto-enregistrement ne change pas le contenu : aucune version.
    let auto = EmpreinteContenu::calculer_octets(None, b"etat 1");
    assert_eq!(
        delta::decider(Some(&premiere), &auto),
        Decision::ZeroDelta,
        "une auto qui ne change rien ne crée pas de version"
    );

    assert_eq!(purge::peut_purger(false, true), Err(Motif::EnCours));
    assert_eq!(
        purge::peut_purger(true, false),
        Err(Motif::EnvoiNonConfirme)
    );
    assert_eq!(purge::peut_purger(true, true), Ok(()));
}

#[test]
fn rolling_d_une_session_auto() {
    let mut versions = Vec::new();
    for numero in 1..=5 {
        versions.push(Version::nouvelle(
            numero,
            Empreinte::calculer(format!("auto {numero}").as_bytes()),
            Nature::Auto,
        ));
    }
    let politique = Politique { max_versions: 3 };
    assert_eq!(rolling::a_compacter(&versions, &politique), vec![2, 3, 4]);
}

#[test]
fn lien_forge_est_refuse() {
    assert_eq!(
        lien::analyser("kdocs://ouvrir/1/.."),
        Err(ErreurLien::Identifiant)
    );
    assert_eq!(
        lien::analyser("kdocs://ouvrir/12?x=1"),
        Err(ErreurLien::Identifiant)
    );
    assert_eq!(lien::analyser("file://ouvrir/12"), Err(ErreurLien::Schema));
}

#[test]
fn revocation_idempotente() {
    let (etat, plan) = revocation::revoquer(EtatCache::Actif);
    assert!(plan.is_some());
    let (etat, plan) = revocation::revoquer(etat);
    assert_eq!(etat, EtatCache::Revoque);
    assert!(plan.is_none());
}
