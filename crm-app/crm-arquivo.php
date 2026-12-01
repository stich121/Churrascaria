<?php
// Arquivo enviado pelo CRM para o Instagram. A API do Instagram não aceita o arquivo junto: ela busca
// num link. Este endereço é público (a Meta não tem login), mas só entrega o arquivo do nome exato
// (48 letras aleatórias + extensão), que vale 24 h e fica fora da pasta pública (crm-midia/publico/ ao lado do config.php).
// Sem banco, sem sessão e sem log do endereço (o nome é o próprio segredo).

const CRM_ARQUIVO_TIPOS = [
    'jpg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
    'm4a' => 'audio/mp4', 'aac' => 'audio/aac', 'wav' => 'audio/wav', 'mp3' => 'audio/mpeg', 'ogg' => 'audio/ogg',
    'mp4' => 'video/mp4',
];
const CRM_ARQUIVO_VALIDADE = 86400;

$nome = (string) ($_GET['t'] ?? '');
if (!preg_match('/^[a-f0-9]{48}\.([a-z0-9]{2,4})$/', $nome, $partes) || !isset(CRM_ARQUIVO_TIPOS[$partes[1]])) {
    http_response_code(404);
    exit;
}

require __DIR__ . '/pasta-privada.php';
$arquivo = CRM_PASTA_PRIVADA . '/crm-midia/publico/' . $nome;
if (!is_file($arquivo) || filemtime($arquivo) < time() - CRM_ARQUIVO_VALIDADE) {
    http_response_code(404);
    exit;
}

header('Content-Type: ' . CRM_ARQUIVO_TIPOS[$partes[1]]);
header('Content-Length: ' . filesize($arquivo));
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
header('Cache-Control: private, max-age=3600');
header('X-Robots-Tag: noindex');
readfile($arquivo);
