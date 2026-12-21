<?php

// HMAC-SHA256 de un respaldo cifrado: php hmac.php <fichero> < frase
// La frase llega por la entrada estandar: en los argumentos la veria cualquiera en la lista de procesos.
// La clave es una subclave derivada de la frase; cambiar la derivacion invalidaria los respaldos ya hechos.
$key = hash('sha256', 'backup-hmac-v1:'.file_get_contents('php://stdin'), true);
$hmac = hash_hmac_file('sha256', $argv[1], $key);
if ($hmac === false) {
    exit(1);
}
echo $hmac, "\n";
