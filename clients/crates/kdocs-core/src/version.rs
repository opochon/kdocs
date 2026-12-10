//! Version d'un document : numéro, empreinte du contenu, nature.

use crate::empreinte::Empreinte;

/// Qui a créé la version.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Nature {
    /// Enregistrement demandé par l'utilisateur.
    Manuelle,
    /// Auto-enregistrement des 5 minutes.
    Auto,
}

/// Une version, telle que la liste du document la montre.
#[derive(Clone, PartialEq, Eq, Debug)]
pub struct Version {
    pub numero: u32,
    pub empreinte: Empreinte,
    pub nature: Nature,
}

impl Version {
    pub fn nouvelle(numero: u32, empreinte: Empreinte, nature: Nature) -> Self {
        Self {
            numero,
            empreinte,
            nature,
        }
    }

    pub fn derniere(versions: &[Self]) -> Option<&Self> {
        versions.last()
    }
}
