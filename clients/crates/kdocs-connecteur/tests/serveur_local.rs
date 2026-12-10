//! Oracle d'intégration : le connecteur contre un **faux serveur HTTP local**.
//!
//! Ce serveur rejoue le contrat réel (`src/Edition/Api.php`, `src/Jonctions/AppairageApi.php`) sur
//! une boucle locale : appairage, état, téléchargement, dépôt de version, conflit, zéro delta et
//! serveur absent. Aucun réseau externe, aucun Word : ce qui est prouvé ici est le protocole.

use kdocs_connecteur::serveur::{ClientEdition, ClientHttp, EtatDocument, Geste};
use std::io::{BufRead, BufReader, Read, Write};
use std::net::{TcpListener, TcpStream};
use std::path::PathBuf;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex};

/// Ce que le faux serveur a reçu, pour que les tests vérifient le contrat à la lettre.
#[derive(Clone, Debug, Default)]
struct Recu {
    autorisations: Vec<String>,
    appairages: Vec<String>,
    versions: Vec<(u32, String, Vec<u8>)>,
    gestes: Vec<String>,
}

#[derive(Default)]
struct Etat {
    contenu: Vec<u8>,
    version: u32,
    nom: String,
    recu: Recu,
}

struct FauxServeur {
    adresse: String,
    etat: Arc<Mutex<Etat>>,
    arret: Arc<AtomicBool>,
    fil: Option<std::thread::JoinHandle<()>>,
}

impl FauxServeur {
    fn demarrer(contenu: &[u8]) -> Self {
        let ecoute = TcpListener::bind("127.0.0.1:0").expect("boucle locale disponible");
        let adresse = format!("http://{}", ecoute.local_addr().expect("adresse locale"));
        let etat = Arc::new(Mutex::new(Etat {
            contenu: contenu.to_vec(),
            version: 1,
            nom: "Rapport annuel.docx".to_string(),
            recu: Recu::default(),
        }));
        let arret = Arc::new(AtomicBool::new(false));
        let etat_fil = etat.clone();
        let arret_fil = arret.clone();
        let fil = std::thread::spawn(move || {
            for flux in ecoute.incoming() {
                if arret_fil.load(Ordering::SeqCst) {
                    break;
                }
                let Ok(flux) = flux else { continue };
                let _ = traiter(flux, &etat_fil);
            }
        });

        Self {
            adresse,
            etat,
            arret,
            fil: Some(fil),
        }
    }

    fn etat(&self) -> std::sync::MutexGuard<'_, Etat> {
        self.etat.lock().expect("état du faux serveur")
    }
}

impl Drop for FauxServeur {
    fn drop(&mut self) {
        self.arret.store(true, Ordering::SeqCst);
        // Réveille `accept` par une connexion immédiate, puis attend la fin du fil.
        if let Some(adresse) = self.adresse.strip_prefix("http://") {
            let _ = TcpStream::connect(adresse);
        }
        if let Some(fil) = self.fil.take() {
            let _ = fil.join();
        }
    }
}

fn traiter(mut flux: TcpStream, etat: &Arc<Mutex<Etat>>) -> std::io::Result<()> {
    let mut lecteur = BufReader::new(flux.try_clone()?);
    let mut ligne = String::new();
    lecteur.read_line(&mut ligne)?;
    let mut morceaux = ligne.split_whitespace();
    let methode = morceaux.next().unwrap_or_default().to_string();
    let chemin = morceaux.next().unwrap_or_default().to_string();

    let mut longueur = 0usize;
    let mut autorisation = String::new();
    let mut type_contenu = String::new();
    loop {
        let mut entete = String::new();
        if lecteur.read_line(&mut entete)? == 0 {
            break;
        }
        let entete = entete.trim_end().to_string();
        if entete.is_empty() {
            break;
        }
        let (nom, valeur) = entete.split_once(':').unwrap_or((&entete, ""));
        match nom.to_ascii_lowercase().as_str() {
            "content-length" => longueur = valeur.trim().parse().unwrap_or(0),
            "authorization" => autorisation = valeur.trim().to_string(),
            "content-type" => type_contenu = valeur.trim().to_string(),
            _ => {}
        }
    }
    let mut corps = vec![0u8; longueur];
    lecteur.read_exact(&mut corps)?;

    let mut etat = etat.lock().expect("état du faux serveur");
    etat.recu.autorisations.push(autorisation);

    let (statut, reponse) = router(&methode, &chemin, &type_contenu, &corps, &mut etat);
    // Le fichier courant porte son empreinte et sa version en en-têtes (contrat du serveur).
    let supplement = if chemin == "/api/v1/edition/documents/42/fichier" {
        format!(
            "X-Ged-Empreinte: {}\r\nX-Ged-Version: {}\r\n",
            empreinte(&etat.contenu),
            etat.version
        )
    } else {
        String::new()
    };
    let entete = format!(
        "HTTP/1.1 {statut} X\r\nContent-Type: application/json; charset=utf-8\r\n\
         Content-Length: {}\r\nConnection: close\r\n{supplement}\r\n",
        reponse.len()
    );
    flux.write_all(entete.as_bytes())?;
    flux.write_all(&reponse)?;
    flux.flush()?;

    Ok(())
}

fn router(
    methode: &str,
    chemin: &str,
    type_contenu: &str,
    corps: &[u8],
    etat: &mut Etat,
) -> (u16, Vec<u8>) {
    match (methode, chemin) {
        ("POST", "/api/v1/appairage/jeton") => {
            let texte = String::from_utf8_lossy(corps).to_string();
            etat.recu.appairages.push(texte);
            (
                200,
                br#"{"jeton":"jeton-de-banc","compte":"utilisateur@exemple.test","ged_nom":"K-GED","expire_le":null}"#
                    .to_vec(),
            )
        }
        ("GET", "/api/v1/edition/documents/42") => {
            let empreinte = empreinte(&etat.contenu);
            let reponse = format!(
                r#"{{"document":42,"nom":"{}","mime":"application/vnd.example","taille":{},"empreinte":"{empreinte}","version":{}}}"#,
                etat.nom,
                etat.contenu.len(),
                etat.version
            );
            (200, reponse.into_bytes())
        }
        ("GET", "/api/v1/edition/documents/42/fichier") => (200, etat.contenu.clone()),
        ("POST", "/api/v1/edition/documents/42/versions") => {
            let (version_base, nom, contenu) = lire_multipart(type_contenu, corps);
            etat.recu.versions.push((version_base, nom, contenu.clone()));
            let nouvelle = empreinte(&contenu);
            if nouvelle == empreinte(&etat.contenu) {
                return (
                    200,
                    format!(
                        r#"{{"version":{},"empreinte":"{nouvelle}","conflit":false,"version_base":{version_base},"version_avant":{},"deja":true}}"#,
                        etat.version, etat.version
                    )
                    .into_bytes(),
                );
            }
            let avant = etat.version;
            let conflit = version_base != avant;
            etat.version = avant + 1;
            etat.contenu = contenu;
            (
                200,
                format!(
                    r#"{{"version":{},"empreinte":"{nouvelle}","conflit":{conflit},"version_base":{version_base},"version_avant":{avant},"deja":false}}"#,
                    etat.version
                )
                .into_bytes(),
            )
        }
        ("POST", chemin) if chemin.starts_with("/api/v1/edition/documents/42/") => {
            let geste = chemin
                .rsplit('/')
                .next()
                .unwrap_or_default()
                .to_string();
            etat.recu.gestes.push(geste);
            (200, b"{}".to_vec())
        }
        ("GET", chemin) if chemin.starts_with("/api/v1/edition/documents/") => (
            404,
            br#"{"erreur":{"etape":"GET","cause":"document introuvable","reference":"0000000000"}}"#
                .to_vec(),
        ),
        _ => (
            404,
            br#"{"erreur":{"etape":"?","cause":"route inconnue","reference":"0000000000"}}"#
                .to_vec(),
        ),
    }
}

/// Lit les trois champs du dépôt : `version_base`, `commentaire` et `fichier`.
fn lire_multipart(type_contenu: &str, corps: &[u8]) -> (u32, String, Vec<u8>) {
    let frontiere = type_contenu
        .split("boundary=")
        .nth(1)
        .unwrap_or_default()
        .trim_matches('"')
        .to_string();
    let marqueur = format!("--{frontiere}");
    let mut version_base = 0u32;
    let mut nom = String::new();
    let mut fichier = Vec::new();

    let texte = String::from_utf8_lossy(corps);
    for partie in texte.split(&marqueur) {
        let Some((entetes, valeur)) = partie.split_once("\r\n\r\n") else {
            continue;
        };
        let valeur = valeur.strip_suffix("\r\n").unwrap_or(valeur);
        if entetes.contains("name=\"version_base\"") {
            version_base = valeur.trim().parse().unwrap_or(0);
        } else if entetes.contains("name=\"fichier\"") {
            nom = entetes
                .split("filename=\"")
                .nth(1)
                .and_then(|reste| reste.split('"').next())
                .unwrap_or_default()
                .to_string();
            fichier = valeur.as_bytes().to_vec();
        }
    }

    (version_base, nom, fichier)
}

fn empreinte(contenu: &[u8]) -> String {
    kdocs_core::empreinte::Empreinte::calculer(contenu)
        .as_str()
        .to_string()
}

fn temporaire(nom: &str) -> PathBuf {
    let dossier = std::env::temp_dir().join(format!("kdocs-test-integration-{nom}"));
    let _ = std::fs::remove_dir_all(&dossier);
    std::fs::create_dir_all(&dossier).expect("dossier de test");
    dossier
}

#[test]
fn l_appairage_echange_le_code_et_rend_un_jeton() {
    let serveur = FauxServeur::demarrer(b"version 1");
    let client = ClientHttp::nouveau(&serveur.adresse, "").expect("client");

    let appairage = client
        .appairer("CODE-UNIQUE", "K7M4QX", "POSTE-03")
        .expect("appairage");

    assert_eq!(appairage.compte, "utilisateur@exemple.test");
    assert_eq!(appairage.jeton, "jeton-de-banc");
    let recu = serveur.etat().recu.appairages.clone();
    assert_eq!(recu.len(), 1);
    assert!(recu[0].contains("CODE-UNIQUE"));
    assert!(recu[0].contains("K7M4QX"));
    assert!(recu[0].contains("POSTE-03"));
}

#[test]
fn ouvrir_telecharge_puis_chaque_enregistrement_cree_une_version() {
    let serveur = FauxServeur::demarrer(b"version 1");
    let dossier = temporaire("versions");
    let client = ClientHttp::nouveau(&serveur.adresse, "jeton-de-banc").expect("client");

    // État du document, comme le fait `kdocs://ouvrir/42`.
    let etat: EtatDocument = client.document(42).expect("état");
    assert_eq!(etat.document, 42);
    assert_eq!(etat.nom, "Rapport annuel.docx");
    assert_eq!(etat.version, 1);
    assert_eq!(etat.empreinte, empreinte(b"version 1"));

    // Téléchargement dans le dossier de travail.
    let chemin = dossier.join("Rapport annuel.docx");
    let telechargement = client.telecharger(42, &chemin).expect("téléchargement");
    assert_eq!(std::fs::read(&chemin).expect("contenu"), b"version 1");
    assert_eq!(telechargement.version, 1);
    assert_eq!(telechargement.empreinte, empreinte(b"version 1"));
    assert!(
        !dossier.join("Rapport annuel.docx.partiel").exists(),
        "le téléchargement passe par un temporaire, jamais laissé derrière"
    );

    // Enregistrement : une version, avec sa version de base.
    std::fs::write(&chemin, b"version 2 enregistree").expect("enregistrement");
    let depot = client
        .deposer_version(
            42,
            &chemin,
            "Rapport annuel.docx",
            1,
            "Enregistré depuis le poste",
        )
        .expect("dépôt");
    assert_eq!(depot.version, 2);
    assert!(!depot.conflit);
    assert!(!depot.deja);
    assert_eq!(depot.empreinte, empreinte(b"version 2 enregistree"));

    let recu = serveur.etat().recu.versions.clone();
    assert_eq!(recu.len(), 1);
    assert_eq!(recu[0].0, 1, "version de base transmise");
    assert_eq!(
        recu[0].1, "Rapport annuel.docx",
        "nom et extension transmis"
    );
    assert_eq!(recu[0].2, b"version 2 enregistree".to_vec());

    // Le jeton d'appareil part bien dans chaque requête, jamais ailleurs.
    assert!(
        serveur
            .etat()
            .recu
            .autorisations
            .iter()
            .all(|entete| entete == "Bearer jeton-de-banc")
    );

    let _ = std::fs::remove_dir_all(&dossier);
}

#[test]
fn un_conflit_devient_une_version_parallele_jamais_un_ecrasement() {
    let serveur = FauxServeur::demarrer(b"version 1");
    let dossier = temporaire("conflit");
    let client = ClientHttp::nouveau(&serveur.adresse, "jeton-de-banc").expect("client");

    // Un autre poste a déjà déposé la v2 : la version de base du poste (1) est périmée.
    let autre = dossier.join("autre.docx");
    std::fs::write(&autre, b"version d un autre poste").expect("contenu");
    client
        .deposer_version(42, &autre, "autre.docx", 1, "")
        .expect("dépôt du premier poste");

    let mien = dossier.join("mien.docx");
    std::fs::write(&mien, b"mon travail").expect("contenu");
    let depot = client
        .deposer_version(42, &mien, "mien.docx", 1, "")
        .expect("dépôt concurrent");

    assert!(depot.conflit, "le conflit est signalé");
    assert_eq!(depot.version, 3);
    assert_eq!(depot.version_avant, 2);
    // Rien n'est écrasé : le contenu du poste concurrent est bien devenu la v3.
    assert!(depot.empreinte == empreinte(b"mon travail"));

    let _ = std::fs::remove_dir_all(&dossier);
}

#[test]
fn un_contenu_identique_est_zero_delta_cote_serveur() {
    let serveur = FauxServeur::demarrer(b"version 1");
    let dossier = temporaire("zero-delta");
    let client = ClientHttp::nouveau(&serveur.adresse, "jeton-de-banc").expect("client");

    let chemin = dossier.join("Rapport annuel.docx");
    std::fs::write(&chemin, b"version 1").expect("contenu identique");

    let depot = client
        .deposer_version(42, &chemin, "Rapport annuel.docx", 1, "")
        .expect("dépôt");

    assert!(depot.deja, "le serveur connaissait déjà ce contenu");
    assert_eq!(depot.version, 1, "aucune version créée");
    assert_eq!(serveur.etat().version, 1);

    let _ = std::fs::remove_dir_all(&dossier);
}

#[test]
fn un_serveur_absent_est_une_erreur_retentable_et_nommee() {
    // Port fermé : on réserve puis on relâche, personne n'écoute.
    let adresse = {
        let ecoute = TcpListener::bind("127.0.0.1:0").expect("port libre");
        format!("127.0.0.1:{}", ecoute.local_addr().expect("adresse").port())
    };
    let client = ClientHttp::nouveau(&format!("http://{adresse}"), "jeton").expect("client");

    let erreur = client.document(42).expect_err("serveur absent");
    assert_eq!(erreur.statut, None, "aucune réponse HTTP");
    assert!(
        !erreur.refus_definitif(),
        "une panne réseau doit être réessayée : la file garde le travail"
    );

    let dossier = temporaire("absent");
    let chemin = dossier.join("note.docx");
    std::fs::write(&chemin, b"travail hors ligne").expect("contenu");
    let erreur = client
        .deposer_version(42, &chemin, "note.docx", 1, "")
        .expect_err("dépôt impossible");
    assert!(!erreur.refus_definitif());
    assert!(chemin.is_file(), "le document de travail reste intact");

    let _ = std::fs::remove_dir_all(&dossier);
}

#[test]
fn les_signaux_d_ouverture_et_de_fermeture_sont_transmis() {
    let serveur = FauxServeur::demarrer(b"version 1");
    let client = ClientHttp::nouveau(&serveur.adresse, "jeton-de-banc").expect("client");

    client.signaler(42, Geste::Ouverture).expect("ouverture");
    client.signaler(42, Geste::Signal).expect("signal");
    client.signaler(42, Geste::Fermeture).expect("fermeture");

    assert_eq!(
        serveur.etat().recu.gestes.clone(),
        vec!["ouverture", "signal", "fermeture"]
    );
}
