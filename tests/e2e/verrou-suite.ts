import { spawn } from 'node:child_process';
import path from 'node:path';

/**
 * Prend le verrou de SUITE sur `gedv2_test` pour toute l'exécution Playwright (voir
 * `tools/verrou-suite.php`). Une autre suite (Playwright ou PHPUnit, depuis n'importe quelle copie
 * de travail ou session) attend son tour au lieu de remettre la base à zéro sous nos parcours.
 *
 * Le verrou est tenu par un processus PHP enfant : il se libère à la fin de l'exécution (teardown
 * renvoyé ci-dessous) ou, si le lanceur meurt, par la fermeture du tube.
 */
export default async function verrouSuite(): Promise<() => Promise<void>> {
  const racine = path.resolve(__dirname, '..', '..');
  const detenteur = spawn('php', [path.join(racine, 'tools', 'verrou-suite.php')], {
    cwd: racine,
    stdio: ['pipe', 'pipe', 'inherit'],
    windowsHide: true,
  });

  await new Promise<void>((resoudre, rejeter) => {
    let tampon = '';
    detenteur.stdout.on('data', (morceau: Buffer) => {
      tampon += morceau.toString();
      const ligne = /VERROU ([0-9.]+)/.exec(tampon);
      if (ligne) {
        const attente = Number(ligne[1]);
        if (attente >= 1) {
          console.log(`[verrou] base de test libérée après ${attente.toFixed(0)} s d'attente`);
        }
        resoudre();
      }
    });
    detenteur.on('error', rejeter);
    detenteur.on('exit', (code) => rejeter(new Error(`verrou de suite non obtenu (code ${String(code)})`)));
  });

  // Les préparations lancées par les tests ne reprennent pas ce verrou (elles gardent le leur).
  process.env.GED_VERROU_SUITE_TENU = '1';

  return async () => {
    detenteur.stdin.end();
    await new Promise<void>((resoudre) => {
      if (detenteur.exitCode !== null) {
        resoudre();
        return;
      }
      detenteur.once('exit', () => resoudre());
    });
  };
}
