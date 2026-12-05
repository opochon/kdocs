<?php
// Sonde en lecture seule : nomme la disparition d'une fixture avant de juger l'interface.
declare(strict_types=1);
require dirname(__DIR__,2).'/vendor/autoload.php';
putenv('DB_NAME=gedv2_test');putenv('APP_ENV=test');
$etat=json_decode((string)file_get_contents(dirname(__DIR__,2).'/var/e2e-ecrans.json'),true);
$pdo=Ged\Base::pdo(new Ged\Config(dirname(__DIR__,2)));
$q=$pdo->prepare('SELECT statut,absent_depuis,supprime_le FROM documents WHERE id=?');
foreach(['a_classer','a_classer_b'] as $cle){
 $q->execute([(int)$etat[$cle]['id']]);$ligne=$q->fetch(PDO::FETCH_ASSOC);
 if(!$ligne || $ligne['statut']!=='a_controler' || $ligne['absent_depuis']!==null || $ligne['supprime_le']!==null){
  fwrite(STDERR,__FILE__.':'.__LINE__.' : fixture '.$cle.' invalide : '.json_encode($ligne).PHP_EOL);exit(1);
 }
}
echo "Banc accueil : deux pièces à classer présentes\n";
