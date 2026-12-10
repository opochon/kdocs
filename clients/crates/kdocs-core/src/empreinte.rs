//! Empreinte du contenu : SHA-256, hexadécimal minuscule, la même que celle du serveur GEDv2.

use sha2::{Digest, Sha256};
use std::fmt;
use std::io::Read;
use std::path::Path;

/// Empreinte d'un contenu, sous forme hexadécimale minuscule (64 caractères).
#[derive(Clone, PartialEq, Eq, Hash)]
pub struct Empreinte(String);

/// Texte qui n'est pas une empreinte SHA-256 hexadécimale.
#[derive(Debug, PartialEq, Eq)]
pub struct EmpreinteInvalide;

impl fmt::Display for EmpreinteInvalide {
    fn fmt(&self, format: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(
            format,
            "empreinte invalide : 64 caractères hexadécimaux attendus"
        )
    }
}

impl fmt::Debug for Empreinte {
    fn fmt(&self, format: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(format, "Empreinte({})", self.0)
    }
}

impl Empreinte {
    /// Empreinte d'un contenu en mémoire.
    pub fn calculer(contenu: &[u8]) -> Self {
        let mut hacheur = Sha256::new();
        hacheur.update(contenu);
        Self::hexadecimal(&hacheur.finalize())
    }

    /// Relit une empreinte venue du serveur ou d'un fichier `.meta.json`.
    pub fn depuis_hex(texte: &str) -> Result<Self, EmpreinteInvalide> {
        let valide = texte.len() == 64 && texte.bytes().all(|octet| octet.is_ascii_hexdigit());
        if !valide {
            return Err(EmpreinteInvalide);
        }
        Ok(Self(texte.to_ascii_lowercase()))
    }

    /// Empreinte d'un fichier, lue en flux : un document de 300 Mo n'est jamais chargé en mémoire.
    ///
    /// L'ouverture est en lecture partagée (`std::fs::File::open`) : Word peut garder le fichier
    /// ouvert pendant qu'on lit l'image stable, sans jamais demander l'exclusivité.
    pub fn calculer_fichier(chemin: &Path) -> std::io::Result<Self> {
        let mut fichier = std::fs::File::open(chemin)?;
        let mut hacheur = Sha256::new();
        let mut tampon = vec![0u8; 64 * 1024];
        loop {
            let lus = match fichier.read(&mut tampon) {
                Ok(0) => break,
                Ok(lus) => lus,
                Err(erreur) if erreur.kind() == std::io::ErrorKind::Interrupted => continue,
                Err(erreur) => return Err(erreur),
            };
            hacheur.update(&tampon[..lus]);
        }
        Ok(Self::hexadecimal(&hacheur.finalize()))
    }

    /// Forme hexadécimale minuscule d'un condensat SHA-256 (partagée avec l'empreinte de contenu).
    pub(crate) fn hexadecimal(digest: &[u8]) -> Self {
        let mut texte = String::with_capacity(digest.len() * 2);
        for octet in digest {
            use fmt::Write as _;
            let _ = write!(texte, "{octet:02x}");
        }
        Self(texte)
    }

    pub fn as_str(&self) -> &str {
        &self.0
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// Vecteurs FIPS 180-2 : la seule façon de prouver qu'on hache comme le serveur.
    #[test]
    fn hache_comme_la_norme() {
        assert_eq!(
            Empreinte::calculer(b"").as_str(),
            "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855"
        );
        assert_eq!(
            Empreinte::calculer(b"abc").as_str(),
            "ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad"
        );
        assert_eq!(
            Empreinte::calculer(b"abcdbcdecdefdefgefghfghighijhijkijkljklmklmnlmnomnopnopq")
                .as_str(),
            "248d6a61d20638b8e5c026930c3e6039a33ce45964ff2167f6ecedd419db06c1"
        );
    }

    #[test]
    fn refuse_ce_qui_n_est_pas_une_empreinte() {
        assert!(Empreinte::depuis_hex("").is_err());
        assert!(Empreinte::depuis_hex(&"a".repeat(63)).is_err());
        assert!(Empreinte::depuis_hex(&"z".repeat(64)).is_err());
        assert!(Empreinte::depuis_hex(&"a".repeat(64)).is_ok());
    }

    #[test]
    fn normalise_en_minuscules() {
        let haute = Empreinte::depuis_hex(&"A".repeat(64)).expect("hexadécimal valide");
        assert_eq!(haute.as_str(), "a".repeat(64));
    }

    #[test]
    fn hache_un_fichier_comme_son_contenu() {
        let dossier = std::env::temp_dir().join("kdocs-test-empreinte-fichier");
        std::fs::create_dir_all(&dossier).expect("dossier de test");
        let chemin = dossier.join("document.docx");
        let contenu = b"contenu stable d'un document de travail".repeat(4096);
        std::fs::write(&chemin, &contenu).expect("écriture du fichier de test");

        let par_fichier = Empreinte::calculer_fichier(&chemin).expect("empreinte du fichier");
        assert_eq!(par_fichier, Empreinte::calculer(&contenu));

        std::fs::remove_file(&chemin).expect("nettoyage du fichier de test");
        let _ = std::fs::remove_dir(&dossier);
    }

    #[test]
    fn un_fichier_absent_est_une_erreur_nommee() {
        let absent = std::env::temp_dir().join("kdocs-test-empreinte-absent.docx");
        let _ = std::fs::remove_file(&absent);
        assert!(Empreinte::calculer_fichier(&absent).is_err());
    }
}
