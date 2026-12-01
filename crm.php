<?php
// O CRM saiu do site e virou um app separado (pasta crm-app/, publicada em outro endereço).
// Este arquivo só existe para favoritos e atalhos antigos: leva para a mesma tela no app.
require __DIR__ . '/auth.php';
require __DIR__ . '/../config.php';

$consultaAntiga = (string) ($_SERVER['QUERY_STRING'] ?? '');
header('Location: ' . urlAppCrm('crm.php' . ($consultaAntiga !== '' ? '?' . $consultaAntiga : '')), true, 302);
exit;
