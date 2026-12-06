<?php
declare(strict_types=1);

// Serveur synthétique à une connexion. Aucune identité ni jeton dans la sortie.
$serveur = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($serveur, false) . "\n";
$client = stream_socket_accept($serveur, 10);
if ($client === false) { exit(2); }
stream_set_timeout($client, 5);
fwrite($client, "* OK serveur synthétique\r\n");
$commandes = [];
while (($ligne = fgets($client)) !== false) {
    [$tag, $commande] = explode(' ', trim($ligne), 2);
    if (str_starts_with($commande, 'AUTHENTICATE XOAUTH2 ')) {
        $correct = base64_decode(substr($commande, 21), true) === "user=depot@example.test\x01auth=Bearer acces-fictif\x01\x01";
        $commandes[] = $correct ? 'XOAUTH2 valide' : 'XOAUTH2 invalide';
        if (($argv[1] ?? '') === 'refus') {
            fwrite($client, '+ ' . base64_encode('{"status":"401"}') . "\r\n");
            $vide = fgets($client);
            $commandes[] = $vide === "\r\n" ? 'challenge termine' : 'challenge incorrect';
            fwrite($client, "$tag NO acces-fictif " . base64_encode('acces-fictif') . "\r\n");
        } else {
            fwrite($client, "$tag " . ($correct ? 'OK' : 'NO') . " authentification\r\n");
        }
    } elseif ($commande === 'CAPABILITY') {
        fwrite($client, "* CAPABILITY IMAP4rev1 AUTH=XOAUTH2 SASL-IR\r\n$tag OK\r\n");
    } elseif (str_starts_with($commande, 'SELECT ') || str_starts_with($commande, 'EXAMINE ')) {
        $commandes[] = $commande;
        fwrite($client, "$tag OK selection\r\n");
    } elseif ($commande === 'UID SEARCH ALL') {
        $commandes[] = $commande;
        fwrite($client, "* SEARCH\r\n$tag OK\r\n");
    } elseif ($commande === 'LOGOUT') {
        fwrite($client, "* BYE\r\n$tag OK\r\n");
        break;
    } else {
        $commandes[] = 'COMMANDE INATTENDUE';
        fwrite($client, "$tag BAD refus\r\n");
    }
}
fclose($client);
fclose($serveur);
echo json_encode($commandes);
