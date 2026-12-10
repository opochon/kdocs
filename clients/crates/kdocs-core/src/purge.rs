//! Purge du document de travail : elle attend deux choses, jamais une seule.

/// Pourquoi la purge n'est pas possible.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Motif {
    /// Office tient encore le fichier ouvert : le supprimer ferait échouer l'enregistrement.
    EnCours,
    /// Le serveur n'a pas confirmé la dernière empreinte : supprimer perdrait le travail.
    EnvoiNonConfirme,
}

/// Purge autorisée seulement si Office a fermé le document **et** si le serveur a confirmé.
pub fn peut_purger(office_ferme: bool, envoi_confirme: bool) -> Result<(), Motif> {
    if !office_ferme {
        return Err(Motif::EnCours);
    }
    if !envoi_confirme {
        return Err(Motif::EnvoiNonConfirme);
    }
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn refuse_pendant_l_edition_meme_si_tout_est_envoye() {
        assert_eq!(peut_purger(false, true), Err(Motif::EnCours));
    }

    #[test]
    fn refuse_si_le_serveur_n_a_pas_confirme_meme_ferme() {
        assert_eq!(peut_purger(true, false), Err(Motif::EnvoiNonConfirme));
    }

    #[test]
    fn refuse_les_deux_conditions_manquantes() {
        assert_eq!(peut_purger(false, false), Err(Motif::EnCours));
    }

    #[test]
    fn autorise_apres_fermeture_et_confirmation() {
        assert_eq!(peut_purger(true, true), Ok(()));
    }
}
