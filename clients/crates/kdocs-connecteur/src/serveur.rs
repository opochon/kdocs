//! Porte HTTP du connecteur : appairage et API d'édition.
//!
//! Le contrat est celui du serveur, prouvé par `src/Edition/Api.php` et
//! `src/Jonctions/AppairageApi.php` :
//!
//! ```text
//! POST /api/v1/appairage/jeton                      {code, verification, poste} → {jeton, compte, ged_nom}
//! GET  /api/v1/edition/documents/{id}                état : {document, nom, mime, taille, empreinte, version}
//! GET  /api/v1/edition/documents/{id}/fichier        le contenu + X-Ged-Empreinte / X-Ged-Version
//! POST /api/v1/edition/documents/{id}/versions       multipart « fichier » + « version_base »
//! POST /api/v1/edition/documents/{id}/ouverture      signal d'ouverture (le serveur s'attache)
//! POST /api/v1/edition/documents/{id}/signal         prolonge l'ouverture
//! POST /api/v1/edition/documents/{id}/fermeture      lève l'ouverture informative
//! ```
//!
//! Le jeton part dans `Authorization: Bearer …` et n'apparaît dans aucun message d'erreur, aucun
//! journal, aucun argument de ligne de commande.

use crate::erreur::ErreurCli;
use serde::{Deserialize, Serialize};
use std::io::Write;
use std::path::Path;
use std::time::Duration;

/// Nom du champ multipart qui porte le contenu (contrat du serveur).
pub const CHAMP_FICHIER: &str = "fichier";

/// État d'un document côté serveur.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct EtatDocument {
    pub document: u32,
    pub nom: String,
    pub mime: String,
    pub taille: u64,
    pub empreinte: String,
    pub version: u32,
}

/// Ce que le serveur a rendu pour un contenu déposé.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Depot {
    pub version: u32,
    pub empreinte: String,
    pub conflit: bool,
    pub version_base: u32,
    pub version_avant: u32,
    /// Vrai quand le serveur connaissait déjà ce contenu : rien n'a été dupliqué.
    pub deja: bool,
}

/// Jeton remis par l'appairage.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Appairage {
    pub jeton: String,
    pub compte: String,
    pub ged_nom: String,
}

/// Contenu téléchargé : l'empreinte et la version viennent des en-têtes du serveur.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Telechargement {
    pub empreinte: String,
    pub version: u32,
    pub octets: u64,
}

/// Gestes d'ouverture compris par l'API.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Geste {
    Ouverture,
    Signal,
    Fermeture,
}

impl Geste {
    fn chemin(self) -> &'static str {
        match self {
            Self::Ouverture => "ouverture",
            Self::Signal => "signal",
            Self::Fermeture => "fermeture",
        }
    }
}

/// Refus ou panne du serveur.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct ErreurServeur {
    /// Code HTTP quand le serveur a répondu (aucun pour une panne réseau).
    pub statut: Option<u16>,
    /// Cause lisible : celle du serveur quand il en donne une.
    pub cause: String,
}

impl ErreurServeur {
    pub fn nouveau(statut: Option<u16>, cause: impl Into<String>) -> Self {
        Self {
            statut,
            cause: cause.into(),
        }
    }

    /// Un refus définitif ne doit pas être réessayé tout seul : réessayer ne changera rien et
    /// empêcherait la file de passer aux documents suivants.
    pub fn refus_definitif(&self) -> bool {
        match self.statut {
            Some(400..=499) => !matches!(self.statut, Some(408 | 425 | 429)),
            _ => false,
        }
    }
}

impl std::fmt::Display for ErreurServeur {
    fn fmt(&self, format: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        match self.statut {
            Some(statut) => write!(format, "HTTP {statut} : {}", self.cause),
            None => write!(format, "serveur injoignable : {}", self.cause),
        }
    }
}

/// Ce que le connecteur attend du serveur. Le banc remplace cette porte par un faux serveur HTTP.
pub trait ClientEdition: Send + Sync {
    fn appairer(
        &self,
        code: &str,
        verification: &str,
        poste: &str,
    ) -> Result<Appairage, ErreurServeur>;
    fn document(&self, document: u32) -> Result<EtatDocument, ErreurServeur>;
    fn telecharger(
        &self,
        document: u32,
        destination: &Path,
    ) -> Result<Telechargement, ErreurServeur>;
    fn deposer_version(
        &self,
        document: u32,
        instantane: &Path,
        nom_fichier: &str,
        version_base: u32,
        commentaire: &str,
    ) -> Result<Depot, ErreurServeur>;
    fn signaler(&self, document: u32, geste: Geste) -> Result<(), ErreurServeur>;
}

/// Client HTTP réel (TLS : SChannel via native-tls, magasin de certificats du poste).
pub struct ClientHttp {
    base: String,
    jeton: String,
    agent: ureq::Agent,
}

impl ClientHttp {
    /// Prépare un client pour une instance. Le jeton est vide pour l'appairage.
    pub fn nouveau(base: &str, jeton: &str) -> Result<Self, ErreurCli> {
        let base = normaliser_base(base)?;
        let configuration = ureq::Agent::config_builder()
            .http_status_as_error(false)
            .timeout_connect(Some(Duration::from_secs(10)))
            .timeout_global(Some(Duration::from_secs(300)))
            .build();
        let agent: ureq::Agent = configuration.into();

        Ok(Self {
            base,
            jeton: jeton.trim().to_string(),
            agent,
        })
    }

    fn url(&self, chemin: &str) -> String {
        format!("{}{}", self.base, chemin)
    }

    fn autorisation(&self) -> String {
        format!("Bearer {}", self.jeton)
    }

    /// Réponse non 2xx : le serveur nomme toujours sa cause (`{"erreur": {"cause": …}}`).
    fn lire_erreur(
        contexte: &str,
        reponse: &mut ureq::http::Response<ureq::Body>,
    ) -> ErreurServeur {
        let statut = reponse.status().as_u16();
        let corps = reponse.body_mut().read_to_string().unwrap_or_default();
        let cause = serde_json::from_str::<ReponseErreur>(&corps)
            .ok()
            .map(|erreur| erreur.erreur.cause)
            .filter(|cause| !cause.trim().is_empty())
            .unwrap_or_else(|| format!("{contexte} : réponse illisible du serveur"));

        ErreurServeur::nouveau(Some(statut), cause)
    }

    /// Convertit une panne de transport en refus réessayable, sans jamais exposer le jeton.
    fn panne(contexte: &str, erreur: ureq::Error) -> ErreurServeur {
        ErreurServeur::nouveau(None, format!("{contexte} : {erreur}"))
    }
}

impl ClientEdition for ClientHttp {
    fn appairer(
        &self,
        code: &str,
        verification: &str,
        poste: &str,
    ) -> Result<Appairage, ErreurServeur> {
        let corps = serde_json::to_vec(&DemandeAppairage {
            code: code.trim(),
            verification: verification.trim(),
            poste: poste.trim(),
        })
        .map_err(|erreur| ErreurServeur::nouveau(None, format!("requête invalide : {erreur}")))?;

        let mut reponse = self
            .agent
            .post(&self.url("/api/v1/appairage/jeton"))
            .header("Content-Type", "application/json")
            .header("Accept", "application/json")
            .send(corps)
            .map_err(|erreur| Self::panne("échange du code d’appairage", erreur))?;

        if !reponse.status().is_success() {
            return Err(Self::lire_erreur(
                "échange du code d’appairage",
                &mut reponse,
            ));
        }
        let corps = reponse.body_mut().read_to_string().map_err(|erreur| {
            ErreurServeur::nouveau(None, format!("réponse d’appairage : {erreur}"))
        })?;
        let brut: ReponseAppairage = serde_json::from_str(&corps).map_err(|erreur| {
            ErreurServeur::nouveau(
                Some(200),
                format!("réponse d’appairage illisible : {erreur}"),
            )
        })?;
        if brut.jeton.trim().is_empty() {
            return Err(ErreurServeur::nouveau(
                Some(200),
                "le serveur n’a remis aucun jeton : le code est peut-être déjà utilisé",
            ));
        }

        Ok(Appairage {
            jeton: brut.jeton,
            compte: brut.compte,
            ged_nom: brut.ged_nom,
        })
    }

    fn document(&self, document: u32) -> Result<EtatDocument, ErreurServeur> {
        let mut reponse = self
            .agent
            .get(&self.url(&format!("/api/v1/edition/documents/{document}")))
            .header("Authorization", &self.autorisation())
            .header("Accept", "application/json")
            .call()
            .map_err(|erreur| Self::panne("état du document", erreur))?;

        if !reponse.status().is_success() {
            return Err(Self::lire_erreur("état du document", &mut reponse));
        }
        let corps = reponse.body_mut().read_to_string().map_err(|erreur| {
            ErreurServeur::nouveau(None, format!("état du document : {erreur}"))
        })?;
        let etat: EtatJson = serde_json::from_str(&corps).map_err(|erreur| {
            ErreurServeur::nouveau(Some(200), format!("état du document illisible : {erreur}"))
        })?;

        Ok(EtatDocument {
            document: etat.document,
            nom: etat.nom,
            mime: etat.mime,
            taille: etat.taille,
            empreinte: etat.empreinte,
            version: etat.version,
        })
    }

    fn telecharger(
        &self,
        document: u32,
        destination: &Path,
    ) -> Result<Telechargement, ErreurServeur> {
        let mut reponse = self
            .agent
            .get(&self.url(&format!("/api/v1/edition/documents/{document}/fichier")))
            .header("Authorization", &self.autorisation())
            .call()
            .map_err(|erreur| Self::panne("téléchargement du document", erreur))?;

        if !reponse.status().is_success() {
            return Err(Self::lire_erreur(
                "téléchargement du document",
                &mut reponse,
            ));
        }
        let empreinte = entete(&reponse, "X-Ged-Empreinte").ok_or_else(|| {
            ErreurServeur::nouveau(
                Some(200),
                "le serveur n’a pas envoyé l’empreinte (X-Ged-Empreinte)",
            )
        })?;
        let version = entete(&reponse, "X-Ged-Version")
            .and_then(|valeur| valeur.trim().parse::<u32>().ok())
            .ok_or_else(|| {
                ErreurServeur::nouveau(
                    Some(200),
                    "le serveur n’a pas envoyé la version (X-Ged-Version)",
                )
            })?;

        if let Some(dossier) = destination.parent() {
            std::fs::create_dir_all(dossier).map_err(|erreur| {
                ErreurServeur::nouveau(
                    None,
                    format!(
                        "le dossier de travail {} ne peut pas être créé : {erreur}",
                        dossier.display()
                    ),
                )
            })?;
        }
        // Écriture dans un temporaire puis renommage : un téléchargement interrompu ne laisse
        // jamais un document de travail tronqué que Word ouvrirait comme un fichier corrompu.
        let temporaire = destination.with_file_name(format!(
            "{}.partiel",
            destination
                .file_name()
                .map(|nom| nom.to_string_lossy().to_string())
                .unwrap_or_else(|| "document".to_string())
        ));
        let mut fichier = std::fs::File::create(&temporaire).map_err(|erreur| {
            ErreurServeur::nouveau(
                None,
                format!(
                    "le document de travail {} ne peut pas être créé : {erreur}",
                    temporaire.display()
                ),
            )
        })?;
        let corps = reponse.into_body();
        let mut lecteur = corps.into_reader();
        let octets = match std::io::copy(&mut lecteur, &mut fichier) {
            Ok(octets) => octets,
            Err(erreur) => {
                let _ = std::fs::remove_file(&temporaire);
                return Err(ErreurServeur::nouveau(
                    None,
                    format!("téléchargement interrompu : {erreur}"),
                ));
            }
        };
        if let Err(erreur) = fichier.flush().and_then(|()| fichier.sync_all()) {
            let _ = std::fs::remove_file(&temporaire);
            return Err(ErreurServeur::nouveau(
                None,
                format!("document de travail non écrit : {erreur}"),
            ));
        }
        drop(fichier);
        if let Err(erreur) = std::fs::rename(&temporaire, destination) {
            let _ = std::fs::remove_file(&temporaire);
            return Err(ErreurServeur::nouveau(
                None,
                format!(
                    "le document de travail {} n’a pas pu être posé : {erreur}",
                    destination.display()
                ),
            ));
        }

        Ok(Telechargement {
            empreinte,
            version,
            octets,
        })
    }

    fn deposer_version(
        &self,
        document: u32,
        instantane: &Path,
        nom_fichier: &str,
        version_base: u32,
        commentaire: &str,
    ) -> Result<Depot, ErreurServeur> {
        let contenu = std::fs::read(instantane).map_err(|erreur| {
            ErreurServeur::nouveau(
                None,
                format!(
                    "l’instantané {} est illisible : {erreur}",
                    instantane.display()
                ),
            )
        })?;
        let frontiere = frontiere_multipart();
        let corps = corps_multipart(&frontiere, version_base, nom_fichier, &contenu, commentaire);

        let mut reponse = self
            .agent
            .post(&self.url(&format!("/api/v1/edition/documents/{document}/versions")))
            .header("Authorization", &self.autorisation())
            .header(
                "Content-Type",
                &format!("multipart/form-data; boundary={frontiere}"),
            )
            .header("Accept", "application/json")
            .send(corps)
            .map_err(|erreur| Self::panne("envoi de la version", erreur))?;

        if !reponse.status().is_success() {
            return Err(Self::lire_erreur("envoi de la version", &mut reponse));
        }
        let corps = reponse.body_mut().read_to_string().map_err(|erreur| {
            ErreurServeur::nouveau(None, format!("réponse d’envoi : {erreur}"))
        })?;
        let depot: DepotJson = serde_json::from_str(&corps).map_err(|erreur| {
            ErreurServeur::nouveau(Some(200), format!("réponse d’envoi illisible : {erreur}"))
        })?;

        Ok(Depot {
            version: depot.version,
            empreinte: depot.empreinte,
            conflit: depot.conflit,
            version_base: depot.version_base,
            version_avant: depot.version_avant,
            deja: depot.deja,
        })
    }

    fn signaler(&self, document: u32, geste: Geste) -> Result<(), ErreurServeur> {
        let mut reponse = self
            .agent
            .post(&self.url(&format!(
                "/api/v1/edition/documents/{document}/{}",
                geste.chemin()
            )))
            .header("Authorization", &self.autorisation())
            .header("Content-Type", "application/json")
            .send("{}".as_bytes())
            .map_err(|erreur| Self::panne("signal d’ouverture", erreur))?;

        if !reponse.status().is_success() {
            return Err(Self::lire_erreur("signal d’ouverture", &mut reponse));
        }

        Ok(())
    }
}

fn normaliser_base(base: &str) -> Result<String, ErreurCli> {
    let base = base.trim().trim_end_matches('/').to_string();
    if !(base.starts_with("http://") || base.starts_with("https://")) {
        return Err(ErreurCli::Configuration(format!(
            "adresse du serveur refusée : « {base} » (http:// ou https:// attendu)"
        )));
    }
    if base.len() <= "https://".len() {
        return Err(ErreurCli::Configuration(
            "adresse du serveur refusée : hôte absent".to_string(),
        ));
    }

    Ok(base)
}

fn entete(reponse: &ureq::http::Response<ureq::Body>, nom: &str) -> Option<String> {
    reponse
        .headers()
        .get(nom)
        .and_then(|valeur| valeur.to_str().ok())
        .map(|valeur| valeur.trim().to_string())
        .filter(|valeur| !valeur.is_empty())
}

/// Frontière multipart unique : jamais dérivée d'une entrée utilisateur.
fn frontiere_multipart() -> String {
    let nanos = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)
        .map(|duree| duree.as_nanos())
        .unwrap_or(0);
    format!("----kdocs{nanos:032x}{:08x}", std::process::id())
}

/// Corps multipart du dépôt de version (RFC 7578) : deux champs texte et le fichier.
pub fn corps_multipart(
    frontiere: &str,
    version_base: u32,
    nom_fichier: &str,
    contenu: &[u8],
    commentaire: &str,
) -> Vec<u8> {
    let mut corps = Vec::with_capacity(contenu.len() + 512);
    let mut champ_texte = |nom: &str, valeur: &str| {
        corps.extend_from_slice(format!("--{frontiere}\r\n").as_bytes());
        corps.extend_from_slice(
            format!("Content-Disposition: form-data; name=\"{nom}\"\r\n\r\n").as_bytes(),
        );
        corps.extend_from_slice(valeur.as_bytes());
        corps.extend_from_slice(b"\r\n");
    };
    champ_texte("version_base", &version_base.to_string());
    champ_texte("commentaire", commentaire);

    corps.extend_from_slice(format!("--{frontiere}\r\n").as_bytes());
    corps.extend_from_slice(
        format!(
            "Content-Disposition: form-data; name=\"{CHAMP_FICHIER}\"; filename=\"{}\"\r\n",
            echapper_nom(nom_fichier)
        )
        .as_bytes(),
    );
    corps.extend_from_slice(b"Content-Type: application/octet-stream\r\n\r\n");
    corps.extend_from_slice(contenu);
    corps.extend_from_slice(b"\r\n");
    corps.extend_from_slice(format!("--{frontiere}--\r\n").as_bytes());

    corps
}

/// Un nom de fichier ne peut pas casser l'en-tête multipart : guillemets et barres inverses
/// échappés, sauts de ligne interdits.
fn echapper_nom(nom: &str) -> String {
    nom.chars()
        .filter(|caractere| !caractere.is_control())
        .map(|caractere| match caractere {
            '"' => "\\\"".to_string(),
            '\\' => "\\\\".to_string(),
            autre => autre.to_string(),
        })
        .collect()
}

#[derive(Serialize)]
struct DemandeAppairage<'a> {
    code: &'a str,
    verification: &'a str,
    poste: &'a str,
}

#[derive(Deserialize)]
struct ReponseAppairage {
    jeton: String,
    #[serde(default)]
    compte: String,
    #[serde(default)]
    ged_nom: String,
}

#[derive(Deserialize)]
struct ReponseErreur {
    erreur: CauseErreur,
}

#[derive(Deserialize)]
struct CauseErreur {
    #[serde(default)]
    cause: String,
}

#[derive(Deserialize)]
struct EtatJson {
    #[serde(default)]
    document: u32,
    #[serde(default)]
    nom: String,
    #[serde(default)]
    mime: String,
    #[serde(default)]
    taille: u64,
    #[serde(default)]
    empreinte: String,
    #[serde(default)]
    version: u32,
}

#[derive(Deserialize)]
struct DepotJson {
    #[serde(default)]
    version: u32,
    #[serde(default)]
    empreinte: String,
    #[serde(default)]
    conflit: bool,
    #[serde(default)]
    version_base: u32,
    #[serde(default)]
    version_avant: u32,
    #[serde(default)]
    deja: bool,
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn l_adresse_du_serveur_est_validee() {
        assert!(ClientHttp::nouveau("https://ged.exemple.test/", "").is_ok());
        assert!(ClientHttp::nouveau("http://127.0.0.1:8080", "").is_ok());
        assert!(ClientHttp::nouveau("ftp://ged.exemple.test", "").is_err());
        assert!(ClientHttp::nouveau("ged.exemple.test", "").is_err());
        assert!(ClientHttp::nouveau("https://", "").is_err());
    }

    #[test]
    fn un_refus_definitif_n_est_pas_retente() {
        assert!(ErreurServeur::nouveau(Some(401), "jeton révoqué").refus_definitif());
        assert!(ErreurServeur::nouveau(Some(403), "droit insuffisant").refus_definitif());
        assert!(ErreurServeur::nouveau(Some(404), "document introuvable").refus_definitif());
        assert!(!ErreurServeur::nouveau(Some(500), "panne").refus_definitif());
        assert!(!ErreurServeur::nouveau(Some(429), "trop de requêtes").refus_definitif());
        assert!(!ErreurServeur::nouveau(None, "réseau").refus_definitif());
    }

    #[test]
    fn le_multipart_porte_les_trois_champs() {
        let corps = corps_multipart(
            "frontiere",
            7,
            "note.docx",
            b"contenu",
            "Enregistré depuis le poste",
        );
        let texte = String::from_utf8_lossy(&corps);
        assert!(texte.contains("--frontiere\r\n"));
        assert!(texte.contains("name=\"version_base\"\r\n\r\n7\r\n"));
        assert!(texte.contains("name=\"commentaire\"\r\n\r\nEnregistré depuis le poste\r\n"));
        assert!(texte.contains("name=\"fichier\"; filename=\"note.docx\""));
        assert!(texte.contains("contenu"));
        assert!(texte.trim_end().ends_with("--frontiere--"));
    }

    #[test]
    fn un_nom_de_fichier_ne_casse_pas_l_entete() {
        assert_eq!(echapper_nom("a\"b\\c\r\n.docx"), "a\\\"b\\\\c.docx");
        assert!(
            !corps_multipart("f", 1, "a\r\nb.docx", b"", "")
                .windows(4)
                .any(|f| f == b"\r\nb")
        );
    }

    #[test]
    fn deux_frontieres_ne_se_ressemblent_pas() {
        assert_ne!(frontiere_multipart(), frontiere_multipart());
    }
}
