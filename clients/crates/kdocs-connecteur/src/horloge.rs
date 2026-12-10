//! Horloge et horodatage : une seule source de temps, remplaçable en test.

use std::sync::Arc;
use std::time::{SystemTime, UNIX_EPOCH};

/// Source de temps du connecteur, en millisecondes depuis l'époque UNIX.
///
/// Tout le code qui date une entrée de file ou un journal passe par ce trait : un test peut donc
/// rejouer une panne de trois heures sans attendre trois heures.
pub trait Horloge: Send + Sync {
    fn millis(&self) -> u64;
}

/// Horloge réelle du poste.
#[derive(Clone, Copy, Debug, Default)]
pub struct HorlogeSysteme;

impl Horloge for HorlogeSysteme {
    fn millis(&self) -> u64 {
        match SystemTime::now().duration_since(UNIX_EPOCH) {
            Ok(duree) => u64::try_from(duree.as_millis()).unwrap_or(u64::MAX),
            // Une horloge antérieure à 1970 est un poste mal réglé : on ne panique pas, on part de 0.
            Err(_) => 0,
        }
    }
}

/// Horloge partagée par les composants d'une même session.
pub type HorlogePartagee = Arc<dyn Horloge>;

/// Date lisible d'un instant, en UTC : `2026-12-10T09:27:30.123Z`.
///
/// Le format est trié comme le temps (comparaison de chaînes = ordre chronologique), ce qui rend le
/// journal et les entrées de file lisibles sans outil.
pub fn horodatage(millis: u64) -> String {
    let secondes = millis / 1_000;
    let milliemes = millis % 1_000;
    let jours = secondes / 86_400;
    let reste = secondes % 86_400;
    let (annee, mois, jour) = civil_depuis_jours(jours);
    let heure = reste / 3_600;
    let minute = (reste % 3_600) / 60;
    let seconde = reste % 60;

    format!("{annee:04}-{mois:02}-{jour:02}T{heure:02}:{minute:02}:{seconde:02}.{milliemes:03}Z")
}

/// Conversion jours-depuis-1970 → (année, mois, jour), algorithme de Howard Hinnant
/// (« chrono-Compatible Low-Level Date Algorithms »), exact pour toutes les dates grégoriennes.
fn civil_depuis_jours(jours: u64) -> (i64, u32, u32) {
    let jours = i64::try_from(jours).unwrap_or(i64::MAX);
    let decalage = jours + 719_468;
    let ere = decalage.div_euclid(146_097);
    let jour_de_l_ere = decalage.rem_euclid(146_097);
    let annee_de_l_ere = (jour_de_l_ere - jour_de_l_ere / 1_460 + jour_de_l_ere / 36_524
        - jour_de_l_ere / 146_096)
        / 365;
    let jour_de_l_annee =
        jour_de_l_ere - (365 * annee_de_l_ere + annee_de_l_ere / 4 - annee_de_l_ere / 100);
    let mois_brut = (5 * jour_de_l_annee + 2) / 153;
    let jour = u32::try_from(jour_de_l_annee - (153 * mois_brut + 2) / 5 + 1).unwrap_or(1);
    let mois = u32::try_from(if mois_brut < 10 {
        mois_brut + 3
    } else {
        mois_brut - 9
    })
    .unwrap_or(1);
    let annee = annee_de_l_ere + ere * 400 + i64::from(mois <= 2);

    (annee, mois, jour)
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::sync::atomic::{AtomicU64, Ordering};

    #[test]
    fn date_l_epoque() {
        assert_eq!(horodatage(0), "1970-01-01T00:00:00.000Z");
    }

    #[test]
    fn date_un_instant_connu() {
        // 1 700 000 000 s = mardi 14 novembre 2023, 22:13:20 UTC.
        assert_eq!(horodatage(1_700_000_000_000), "2023-11-14T22:13:20.000Z");
        assert_eq!(horodatage(1_700_000_000_999), "2023-11-14T22:13:20.999Z");
    }

    #[test]
    fn franchit_les_annees_bissextiles() {
        // 29 février 2024, 00:00:00 UTC.
        assert_eq!(horodatage(1_709_164_800_000), "2024-02-29T00:00:00.000Z");
        // 1er mars 2024, 00:00:00 UTC.
        assert_eq!(horodatage(1_709_251_200_000), "2024-03-01T00:00:00.000Z");
    }

    #[test]
    fn le_format_se_trie_comme_le_temps() {
        assert!(horodatage(1_700_000_000_000) < horodatage(1_700_000_001_000));
    }

    struct HorlogeDeBanc(AtomicU64);

    impl Horloge for HorlogeDeBanc {
        fn millis(&self) -> u64 {
            self.0.load(Ordering::SeqCst)
        }
    }

    impl HorlogeDeBanc {
        fn avancer(&self, millis: u64) {
            self.0.fetch_add(millis, Ordering::SeqCst);
        }
    }

    #[test]
    fn une_horloge_de_banc_se_controle() {
        let horloge = HorlogeDeBanc(AtomicU64::new(1_700_000_000_000));
        assert_eq!(horloge.millis(), 1_700_000_000_000);
        horloge.avancer(2_500);
        assert_eq!(horloge.millis(), 1_700_000_002_500);
    }
}
