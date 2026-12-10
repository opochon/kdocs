//! Coffre : le contrat du chiffrement local.
//!
//! L'implémentation réelle (AEAD d'une bibliothèque auditée) arrive avec le client « montage ».
//! Ce module ne définit que le contrat, plus un coffre de banc réservé aux tests.

/// Contenu scellé illisible (mauvaise clé, en-tête inconnu, contenu tronqué).
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub struct CoffreIllisible;

/// Ce qu'un coffre doit savoir faire.
pub trait Coffre {
    /// Chiffre un contenu en clair.
    fn sceller(&self, clair: &[u8]) -> Vec<u8>;
    /// Déchiffre un contenu scellé.
    fn ouvrir(&self, scelle: &[u8]) -> Result<Vec<u8>, CoffreIllisible>;
}

/// Coffre de banc : XOR à clé fixe. **Tests uniquement**, jamais dans un binaire livré.
#[doc(hidden)]
pub struct CoffreDeBanc {
    pub cle: u8,
}

const EN_TETE_BANC: u8 = 0xa5;

impl Coffre for CoffreDeBanc {
    fn sceller(&self, clair: &[u8]) -> Vec<u8> {
        let mut sortie = Vec::with_capacity(clair.len() + 1);
        sortie.push(EN_TETE_BANC);
        sortie.extend(clair.iter().map(|octet| octet ^ self.cle));
        sortie
    }

    fn ouvrir(&self, scelle: &[u8]) -> Result<Vec<u8>, CoffreIllisible> {
        match scelle.split_first() {
            Some((en_tete, corps)) if *en_tete == EN_TETE_BANC => {
                Ok(corps.iter().map(|octet| octet ^ self.cle).collect())
            }
            _ => Err(CoffreIllisible),
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn aller_retour() {
        let coffre = CoffreDeBanc { cle: 0x5a };
        let clair = b"contenu du document";
        let scelle = coffre.sceller(clair);
        assert_ne!(scelle, clair);
        assert_eq!(coffre.ouvrir(&scelle), Ok(clair.to_vec()));
    }

    #[test]
    fn mauvaise_cle_ne_rend_pas_le_clair() {
        let scelle = CoffreDeBanc { cle: 0x5a }.sceller(b"secret");
        assert_ne!(
            CoffreDeBanc { cle: 0x11 }.ouvrir(&scelle),
            Ok(b"secret".to_vec())
        );
    }

    #[test]
    fn contenu_trinque_est_refuse() {
        let coffre = CoffreDeBanc { cle: 1 };
        assert_eq!(coffre.ouvrir(&[]), Err(CoffreIllisible));
        assert_eq!(coffre.ouvrir(&[0x00, 1, 2]), Err(CoffreIllisible));
    }
}
