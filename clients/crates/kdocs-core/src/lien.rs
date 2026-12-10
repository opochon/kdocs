//! Analyse stricte du lien `kdocs://`.
//!
//! Le lien ne porte qu'une action et un identifiant numérique : `kdocs://ouvrir/1234`. Tout le
//! reste est refusé — c'est la règle du secteur « édition depuis le poste ».

/// Demande d'ouverture.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub struct Ouverture {
    pub document: u32,
}

/// Ce qui peut être faux dans un lien.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum ErreurLien {
    /// Le schéma n'est pas `kdocs://`.
    Schema,
    /// L'action n'est pas `ouvrir`.
    Action,
    /// L'identifiant n'est pas un entier positif.
    Identifiant,
    /// Il manque la barre, ou la forme générale ne convient pas.
    Forme,
}

pub const SCHEMA: &str = "kdocs://";
pub const ACTION: &str = "ouvrir";

/// Refuse tout ce qui n'est pas exactement `kdocs://ouvrir/<entier positif>`.
pub fn analyser(lien: &str) -> Result<Ouverture, ErreurLien> {
    let reste = lien.strip_prefix(SCHEMA).ok_or(ErreurLien::Schema)?;
    let (action, identifiant) = reste.split_once('/').ok_or(ErreurLien::Forme)?;

    if action != ACTION {
        return Err(ErreurLien::Action);
    }
    if identifiant.is_empty() || !identifiant.bytes().all(|octet| octet.is_ascii_digit()) {
        return Err(ErreurLien::Identifiant);
    }

    let document: u32 = identifiant.parse().map_err(|_| ErreurLien::Identifiant)?;
    if document == 0 {
        return Err(ErreurLien::Identifiant);
    }
    Ok(Ouverture { document })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn accepte_le_lien_canonique() {
        assert_eq!(
            analyser("kdocs://ouvrir/1234"),
            Ok(Ouverture { document: 1234 })
        );
    }

    #[test]
    fn refuse_un_autre_schema() {
        assert_eq!(analyser("https://ouvrir/1"), Err(ErreurLien::Schema));
        assert_eq!(analyser("KDOCS://ouvrir/1"), Err(ErreurLien::Schema));
    }

    #[test]
    fn refuse_une_autre_action() {
        assert_eq!(analyser("kdocs://supprimer/1"), Err(ErreurLien::Action));
        assert_eq!(
            analyser("kdocs://ouvrir-fichier/1"),
            Err(ErreurLien::Action)
        );
    }

    #[test]
    fn refuse_un_identifiant_non_numerique() {
        assert_eq!(analyser("kdocs://ouvrir/abc"), Err(ErreurLien::Identifiant));
        assert_eq!(analyser("kdocs://ouvrir/-1"), Err(ErreurLien::Identifiant));
        assert_eq!(analyser("kdocs://ouvrir/1e3"), Err(ErreurLien::Identifiant));
    }

    #[test]
    fn refuse_un_document_zero() {
        assert_eq!(analyser("kdocs://ouvrir/0"), Err(ErreurLien::Identifiant));
    }

    #[test]
    fn refuse_un_chemin_ou_une_requete_en_plus() {
        assert_eq!(
            analyser("kdocs://ouvrir/12/autre"),
            Err(ErreurLien::Identifiant)
        );
        assert_eq!(
            analyser("kdocs://ouvrir/12?x=1"),
            Err(ErreurLien::Identifiant)
        );
        assert_eq!(
            analyser("kdocs://ouvrir/12#frag"),
            Err(ErreurLien::Identifiant)
        );
    }

    #[test]
    fn refuse_un_lien_incomplet() {
        assert_eq!(analyser("kdocs://ouvrir"), Err(ErreurLien::Forme));
        assert_eq!(analyser("kdocs://"), Err(ErreurLien::Forme));
        assert_eq!(analyser("kdocs://ouvrir/"), Err(ErreurLien::Identifiant));
    }

    #[test]
    fn refuse_un_identifiant_trop_grand() {
        assert_eq!(
            analyser("kdocs://ouvrir/4294967296"),
            Err(ErreurLien::Identifiant)
        );
    }
}
