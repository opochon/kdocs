//! Oracles de l'empreinte de contenu sur des documents réels et sur un docx fabriqué.
//!
//! Les trois fixtures `donnees/libreoffice-*.docx` viennent du test réel du 10.12.2026 (LibreOffice
//! sur le document 134) : même contenu enregistré, réenregistré sans changement, puis modifié.

use kdocs_core::contenu::EmpreinteContenu;
use kdocs_core::empreinte::Empreinte;
use std::io::{Cursor, Write as _};
use std::path::{Path, PathBuf};

fn donnees(nom: &str) -> PathBuf {
    Path::new(env!("CARGO_MANIFEST_DIR"))
        .join("tests")
        .join("donnees")
        .join(nom)
}

fn octets(nom: &str) -> Vec<u8> {
    std::fs::read(donnees(nom)).expect("fixture lisible")
}

fn empreinte_contenu(nom: &str) -> String {
    EmpreinteContenu::calculer_fichier(&donnees(nom))
        .expect("empreinte de contenu")
        .as_str()
        .to_string()
}

/// Le défaut du test réel : LibreOffice réenregistre sans changement, les octets changent (le paquet
/// est réécrit) mais l'utilisateur n'a rien modifié — aucune version ne doit être créée.
#[test]
fn un_reenregistrement_sans_changement_a_la_meme_empreinte_de_contenu() {
    let initial = octets("libreoffice-enregistre.docx");
    let reenregistre = octets("libreoffice-reenregistre-sans-changement.docx");
    assert_ne!(
        Empreinte::calculer(&initial),
        Empreinte::calculer(&reenregistre),
        "les octets du paquet changent bien au réenregistrement"
    );

    assert_eq!(
        empreinte_contenu("libreoffice-enregistre.docx"),
        empreinte_contenu("libreoffice-reenregistre-sans-changement.docx"),
        "zéro delta : le contenu, lui, est identique"
    );
}

#[test]
fn une_modification_reelle_change_l_empreinte_de_contenu() {
    assert_ne!(
        empreinte_contenu("libreoffice-enregistre.docx"),
        empreinte_contenu("libreoffice-modification-1.docx"),
        "une vraie modification doit créer une version"
    );
}

/// Fabrique un docx minimal en mémoire (entrées stockées : aucune compression à décoder).
fn docx(document: &str, core: &str) -> Vec<u8> {
    let mut curseur = Cursor::new(Vec::new());
    {
        let mut archive = zip::ZipWriter::new(&mut curseur);
        let options = zip::write::SimpleFileOptions::default()
            .compression_method(zip::CompressionMethod::Stored);
        for (nom, contenu) in [
            ("[Content_Types].xml", "<Types/>"),
            ("word/document.xml", document),
            ("docProps/core.xml", core),
            (
                "docProps/app.xml",
                "<Properties><TotalTime>1</TotalTime></Properties>",
            ),
        ] {
            archive.start_file(nom, options).expect("entrée ZIP");
            archive.write_all(contenu.as_bytes()).expect("contenu ZIP");
        }
        archive.finish().expect("ZIP terminé");
    }
    curseur.into_inner()
}

#[test]
fn un_docx_synthetique_ou_seul_document_xml_change_est_different() {
    let avant = docx("<w:document>avant</w:document>", "<modified>m</modified>");
    let apres = docx("<w:document>apres</w:document>", "<modified>m</modified>");
    assert_ne!(
        EmpreinteContenu::calculer_octets(Some("synthetique.docx"), &avant),
        EmpreinteContenu::calculer_octets(Some("synthetique.docx"), &apres)
    );
}

/// La preuve que l'exclusion porte sur les seules métadonnées d'enregistrement : un docx dont seule
/// la date de modification (`docProps/core.xml`) change n'est pas un contenu différent.
#[test]
fn un_docx_synthetique_ou_seules_les_metadonnees_changent_est_identique() {
    let avant = docx(
        "<w:document>texte</w:document>",
        "<modified>2026-12-10T09:00:00Z</modified>",
    );
    let apres = docx(
        "<w:document>texte</w:document>",
        "<modified>2026-12-10T11:53:00Z</modified>",
    );
    assert_ne!(avant, apres, "les octets du paquet changent bien");
    assert_eq!(
        EmpreinteContenu::calculer_octets(Some("synthetique.docx"), &avant),
        EmpreinteContenu::calculer_octets(Some("synthetique.docx"), &apres)
    );
}
