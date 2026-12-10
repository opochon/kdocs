//! Erreurs nommées du connecteur.
//!
//! Règle du dépôt : une erreur se nomme, jamais un échec muet. Chaque variante porte la cause
//! lisible telle qu'elle part au journal local et à la console.

use kdocs_core::{lien, purge};
use std::fmt;

/// Tout ce qui peut empêcher le connecteur d'aboutir.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum ErreurCli {
    /// Ligne de commande incorrecte.
    Usage(String),
    /// Configuration absente ou illisible (dossier utilisateur, fichier `config.json`).
    Configuration(String),
    /// Jeton d'appareil absent, illisible ou refusé par DPAPI.
    Jeton(String),
    /// Registre Windows (protocole `kdocs://`) inaccessible.
    Registre(String),
    /// Refus ou panne du serveur.
    Serveur(String),
    /// Fichier local (téléchargement, instantané, document de travail).
    Fichier(String),
    /// File d'envoi persistante.
    File(String),
    /// Installation ou désinstallation.
    Installation(String),
    /// Lien `kdocs://` refusé par la règle du socle.
    Lien(lien::ErreurLien),
    /// Purge refusée par la règle du socle.
    Purge(purge::Motif),
}

impl fmt::Display for ErreurCli {
    fn fmt(&self, format: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Usage(cause) => write!(format, "usage : {cause}"),
            Self::Configuration(cause) => write!(format, "configuration : {cause}"),
            Self::Jeton(cause) => write!(format, "jeton : {cause}"),
            Self::Registre(cause) => write!(format, "registre Windows : {cause}"),
            Self::Serveur(cause) => write!(format, "serveur : {cause}"),
            Self::Fichier(cause) => write!(format, "fichier : {cause}"),
            Self::File(cause) => write!(format, "file d’envoi : {cause}"),
            Self::Installation(cause) => write!(format, "installation : {cause}"),
            Self::Lien(erreur) => match erreur {
                lien::ErreurLien::Schema => {
                    write!(format, "lien refusé : le schéma doit être kdocs://")
                }
                lien::ErreurLien::Action => {
                    write!(format, "lien refusé : seule l’action « ouvrir » existe")
                }
                lien::ErreurLien::Identifiant => {
                    write!(
                        format,
                        "lien refusé : identifiant de document absent ou invalide"
                    )
                }
                lien::ErreurLien::Forme => {
                    write!(
                        format,
                        "lien refusé : forme attendue kdocs://ouvrir/<numéro>"
                    )
                }
            },
            Self::Purge(motif) => match motif {
                purge::Motif::EnCours => write!(
                    format,
                    "purge refusée : Office tient encore le document ouvert"
                ),
                purge::Motif::EnvoiNonConfirme => write!(
                    format,
                    "purge refusée : le serveur n’a pas confirmé la dernière version"
                ),
            },
        }
    }
}

impl std::error::Error for ErreurCli {}

impl From<lien::ErreurLien> for ErreurCli {
    fn from(erreur: lien::ErreurLien) -> Self {
        Self::Lien(erreur)
    }
}

impl From<purge::Motif> for ErreurCli {
    fn from(motif: purge::Motif) -> Self {
        Self::Purge(motif)
    }
}

impl From<std::io::Error> for ErreurCli {
    fn from(erreur: std::io::Error) -> Self {
        Self::Fichier(erreur.to_string())
    }
}
