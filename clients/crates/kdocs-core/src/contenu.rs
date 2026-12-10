//! Empreinte de contenu : ce qui distingue une vraie modification d'un réenregistrement à vide.
//!
//! Word, Excel, PowerPoint et LibreOffice **réécrivent toujours** les propriétés d'enregistrement
//! quand ils enregistrent : date de modification, durée d'édition, révision, application… Les octets
//! du fichier changent donc même quand l'utilisateur n'a rien modifié. Comparer le SHA-256 des octets
//! créait une version pour rien (constat du test réel du 10.12.2026, document 134).
//!
//! Pour les paquets, l'empreinte de contenu porte donc sur **ce que l'utilisateur voit** : les
//! entrées du ZIP lues décompressées, dans l'ordre de leurs noms, en excluant les seules parties de
//! métadonnées d'enregistrement.
//!
//! - OOXML (ECMA-376 Part 2, Open Packaging Conventions) : la partie « Core Properties »
//!   (`docProps/core.xml`, §10.1.5 de la Part 2 : `created`, `modified`, `lastModifiedBy`,
//!   `revision`…) et la partie « Extended Properties » (`docProps/app.xml`, ECMA-376 Part 1 §15.2 :
//!   `Application`, `AppVersion`, `TotalTime`…) sont exclues.
//! - OpenDocument (OASIS ODF) : `meta.xml`, qui porte `<office:meta>` (§3.2 de l'ODF 1.2 Part 1 ;
//!   `meta:creation-date`, `dc:date`, `meta:editing-duration`, `meta:editing-cycles`…). `settings.xml`
//!   (§3.10) n'est **pas** exclu : aucune fixture réelle ne prouve qu'il change sans modification.
//!
//! Tout autre format — et tout paquet que la bibliothèque ZIP ne sait pas lire — retombe sur le
//! SHA-256 des octets. Un paquet illisible n'émet jamais d'erreur bloquante : au pire, la version est
//! créée (jamais de faux « zéro delta » qui perdrait un enregistrement).

use crate::empreinte::Empreinte;
use sha2::{Digest, Sha256};
use std::fmt;
use std::fs::File;
use std::io::{self, Cursor, ErrorKind, Read, Seek};
use std::path::Path;

/// Famille d'un paquet dont les métadonnées d'enregistrement ne comptent pas.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
enum Paquet {
    /// Paquet OOXML : docx, docm, xlsx, pptx… (ECMA-376 Part 2).
    Ooxml,
    /// Paquet OpenDocument : odt, ods, odp (OASIS ODF).
    OpenDocument,
}

/// Empreinte de contenu d'un document, hexadécimale minuscule (64 caractères).
///
/// Pour un paquet OOXML ou ODF, elle ne dépend pas des métadonnées d'enregistrement ; pour tout autre
/// fichier, elle vaut exactement le SHA-256 des octets, comme `Empreinte`.
#[derive(Clone, PartialEq, Eq, Hash)]
pub struct EmpreinteContenu(Empreinte);

impl fmt::Debug for EmpreinteContenu {
    fn fmt(&self, format: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(format, "EmpreinteContenu({})", self.0.as_str())
    }
}

impl EmpreinteContenu {
    /// Empreinte de contenu d'un fichier, d'après son extension.
    ///
    /// Le fichier est confié au décodeur ZIP en flux : un document de 300 Mo n'est jamais chargé en
    /// mémoire. Si l'ouverture ou la lecture du paquet échoue, on retombe sur le SHA-256 des octets.
    pub fn calculer_fichier(chemin: &Path) -> io::Result<Self> {
        if let Some(paquet) = paquet_du_fichier(chemin)
            && let Ok(fichier) = File::open(chemin)
            && let Ok(empreinte) = empreinte_paquet(fichier, paquet)
        {
            return Ok(empreinte);
        }
        Ok(Self(Empreinte::calculer_fichier(chemin)?))
    }

    /// Empreinte de contenu d'octets déjà en mémoire, `nom` donnant le format par son extension
    /// (`None` : SHA-256 des octets). Sert aux bancs et aux tests ; le connecteur lit des fichiers.
    pub fn calculer_octets(nom: Option<&str>, octets: &[u8]) -> Self {
        if let Some(paquet) = nom.and_then(paquet_du_nom)
            && let Ok(empreinte) = empreinte_paquet(Cursor::new(octets), paquet)
        {
            return empreinte;
        }
        Self(Empreinte::calculer(octets))
    }

    pub fn as_str(&self) -> &str {
        self.0.as_str()
    }
}

/// Format d'après l'extension du fichier ; `None` pour tout ce qui n'est pas un paquet connu.
fn paquet_du_fichier(chemin: &Path) -> Option<Paquet> {
    chemin
        .file_name()
        .and_then(|nom| nom.to_str())
        .and_then(paquet_du_nom)
}

fn paquet_du_nom(nom: &str) -> Option<Paquet> {
    let extension = Path::new(nom).extension()?.to_str()?.to_ascii_lowercase();
    match extension.as_str() {
        // OOXML : traitement de texte, tableur, présentation, et leurs variantes macro ou modèle.
        "docx" | "docm" | "dotx" | "dotm" | "xlsx" | "xlsm" | "xltx" | "xltm" | "xlsb" | "pptx"
        | "pptm" | "potx" | "potm" | "ppsx" | "ppsm" => Some(Paquet::Ooxml),
        // OpenDocument : texte, classeur, présentation.
        "odt" | "ods" | "odp" => Some(Paquet::OpenDocument),
        _ => None,
    }
}

/// Partie de métadonnées d'enregistrement, exclue de l'empreinte de contenu.
///
/// Les noms de parties OPC ne sont pas sensibles à la casse ; la comparaison l'est donc aussi peu.
fn est_metadonnee(paquet: Paquet, nom: &str) -> bool {
    let nom = nom.trim_start_matches('/');
    match paquet {
        Paquet::Ooxml => {
            nom.eq_ignore_ascii_case("docProps/core.xml")
                || nom.eq_ignore_ascii_case("docProps/app.xml")
        }
        Paquet::OpenDocument => nom.eq_ignore_ascii_case("meta.xml"),
    }
}

/// Empreinte des entrées du paquet : nom + contenu décompressé, triées par nom.
///
/// Chaque entrée est condensée séparément puis le condensat est mêlé au nom : la longueur du nom est
/// inscrite avant lui, si bien que deux paquets différents ne peuvent pas produire la même suite
/// d'octets. Les répertoires ne portent pas de contenu et sont ignorés.
fn empreinte_paquet<R: Read + Seek>(
    lecteur: R,
    paquet: Paquet,
) -> zip::result::ZipResult<EmpreinteContenu> {
    let mut archive = zip::ZipArchive::new(lecteur)?;
    let mut entrees: Vec<(String, [u8; 32])> = Vec::with_capacity(archive.len());
    let mut tampon = vec![0u8; 64 * 1024];

    for indice in 0..archive.len() {
        let mut entree = archive.by_index(indice)?;
        if entree.is_dir() {
            continue;
        }
        let nom = entree.name()?.into_owned();
        if est_metadonnee(paquet, &nom) {
            continue;
        }
        let mut interieur = Sha256::new();
        loop {
            match entree.read(&mut tampon) {
                Ok(0) => break,
                Ok(lus) => interieur.update(&tampon[..lus]),
                Err(erreur) if erreur.kind() == ErrorKind::Interrupted => continue,
                Err(erreur) => return Err(zip::result::ZipError::Io(erreur)),
            }
        }
        entrees.push((nom, interieur.finalize().into()));
    }

    // Ordre des entrées indépendant de l'ordre du ZIP : c'est le producteur qui décide de celui-ci.
    entrees.sort_by(|gauche, droite| gauche.0.as_bytes().cmp(droite.0.as_bytes()));

    let mut hacheur = Sha256::new();
    for (nom, condensat) in &entrees {
        let longueur = u64::try_from(nom.len()).unwrap_or(u64::MAX);
        hacheur.update(longueur.to_le_bytes());
        hacheur.update(nom.as_bytes());
        hacheur.update(condensat);
    }
    Ok(EmpreinteContenu(Empreinte::hexadecimal(
        &hacheur.finalize(),
    )))
}

#[cfg(test)]
mod tests {
    use super::*;

    /// Fabrique un ZIP en mémoire, entrées stockées (aucune compression, lisible sans option).
    fn paquet_zip(entrees: &[(&str, &[u8])]) -> Vec<u8> {
        use std::io::Write as _;
        let mut curseur = Cursor::new(Vec::new());
        {
            let mut archive = zip::ZipWriter::new(&mut curseur);
            let options = zip::write::SimpleFileOptions::default()
                .compression_method(zip::CompressionMethod::Stored);
            for (nom, contenu) in entrees {
                archive.start_file(*nom, options).expect("entrée ZIP");
                archive.write_all(contenu).expect("contenu ZIP");
            }
            archive.finish().expect("ZIP terminé");
        }
        curseur.into_inner()
    }

    fn docx(document: &[u8], core: &[u8]) -> Vec<u8> {
        paquet_zip(&[
            ("[Content_Types].xml", b"<Types/>"),
            ("word/document.xml", document),
            ("docProps/core.xml", core),
            (
                "docProps/app.xml",
                b"<Properties><TotalTime>3</TotalTime></Properties>",
            ),
        ])
    }

    #[test]
    fn seules_les_metadonnees_d_enregistrement_sont_ignorees() {
        let avant = docx(
            b"<w:document>texte</w:document>",
            b"<modified>2026-12-10T09:00</modified>",
        );
        let apres = docx(
            b"<w:document>texte</w:document>",
            b"<modified>2026-12-10T11:53</modified>",
        );
        assert_ne!(avant, apres, "les octets changent bien");
        assert_eq!(
            EmpreinteContenu::calculer_octets(Some("essai.docx"), &avant),
            EmpreinteContenu::calculer_octets(Some("essai.docx"), &apres),
            "une date de modification recopiée ne fait pas un contenu différent"
        );
    }

    #[test]
    fn le_contenu_du_document_compte() {
        let avant = docx(b"<w:document>avant</w:document>", b"<modified>m</modified>");
        let apres = docx(b"<w:document>apres</w:document>", b"<modified>m</modified>");
        assert_ne!(
            EmpreinteContenu::calculer_octets(Some("essai.docx"), &avant),
            EmpreinteContenu::calculer_octets(Some("essai.docx"), &apres),
            "un vrai changement doit créer une version"
        );
    }

    #[test]
    fn l_ordre_des_entrees_du_zip_ne_compte_pas() {
        let ordre = docx(b"<w:document>texte</w:document>", b"<modified>m</modified>");
        let inverse = paquet_zip(&[
            (
                "docProps/app.xml",
                b"<Properties><TotalTime>3</TotalTime></Properties>",
            ),
            ("docProps/core.xml", b"<modified>m</modified>"),
            ("word/document.xml", b"<w:document>texte</w:document>"),
            ("[Content_Types].xml", b"<Types/>"),
        ]);
        assert_ne!(ordre, inverse);
        assert_eq!(
            EmpreinteContenu::calculer_octets(Some("essai.docx"), &ordre),
            EmpreinteContenu::calculer_octets(Some("essai.docx"), &inverse)
        );
    }

    #[test]
    fn odf_ignore_meta_xml_mais_pas_settings_xml() {
        let odt = |meta: &[u8], settings: &[u8]| {
            paquet_zip(&[
                ("mimetype", b"application/vnd.oasis.opendocument.text"),
                ("content.xml", b"<office:document-content/>"),
                ("meta.xml", meta),
                ("settings.xml", settings),
            ])
        };
        let avant = odt(b"<meta:creation-date>1</meta:creation-date>", b"<a/>");
        let apres = odt(b"<meta:creation-date>2</meta:creation-date>", b"<a/>");
        assert_ne!(avant, apres);
        assert_eq!(
            EmpreinteContenu::calculer_octets(Some("lettre.odt"), &avant),
            EmpreinteContenu::calculer_octets(Some("lettre.odt"), &apres),
            "meta.xml est une métadonnée d'enregistrement"
        );
        let autre_reglage = odt(b"<meta:creation-date>1</meta:creation-date>", b"<b/>");
        assert_ne!(
            EmpreinteContenu::calculer_octets(Some("lettre.odt"), &avant),
            EmpreinteContenu::calculer_octets(Some("lettre.odt"), &autre_reglage),
            "settings.xml n'est pas exclu : aucune fixture ne le justifie"
        );
    }

    #[test]
    fn tout_autre_format_garde_l_empreinte_des_octets() {
        let octets = b"%PDF-1.7 contenu";
        assert_eq!(
            EmpreinteContenu::calculer_octets(Some("rapport.pdf"), octets).as_str(),
            Empreinte::calculer(octets).as_str()
        );
        assert_eq!(
            EmpreinteContenu::calculer_octets(None, octets).as_str(),
            Empreinte::calculer(octets).as_str()
        );
    }

    /// Un fichier d'extension docx qui n'est pas un ZIP ne doit jamais échouer : on hache les octets.
    #[test]
    fn un_paquet_illisible_retombe_sur_les_octets() {
        let octets = b"ceci n'est pas un zip";
        assert_eq!(
            EmpreinteContenu::calculer_octets(Some("casse.docx"), octets).as_str(),
            Empreinte::calculer(octets).as_str()
        );
        assert_ne!(
            EmpreinteContenu::calculer_octets(Some("casse.docx"), octets).as_str(),
            EmpreinteContenu::calculer_octets(Some("casse.docx"), b"ceci n'est pas un zip ")
                .as_str()
        );
    }

    #[test]
    fn un_fichier_absent_est_une_erreur_nommee() {
        let absent = std::env::temp_dir().join("kdocs-test-contenu-absent.docx");
        let _ = std::fs::remove_file(&absent);
        assert!(EmpreinteContenu::calculer_fichier(&absent).is_err());
    }
}
