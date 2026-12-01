<?php
// Entrega um arquivo recebido no CRM (foto, áudio, vídeo ou documento), só para o desenvolvedor.
// O webhook do WhatsApp traz só o id do arquivo: aqui se pede a URL à Meta (com o token, que nunca
// vai ao navegador), baixa e guarda uma cópia em ../crm-midia/ (fora da public_html), porque a Meta
// apaga os arquivos depois de um tempo. Messenger e Instagram mandam a URL do arquivo direto.
// O navegador nunca executa o arquivo: tipo fixo da lista abaixo, nosniff, CSP que bloqueia tudo e
// documento sempre como download.

require __DIR__ . '/auth.php';
require __DIR__ . '/../config.php';
require_once __DIR__ . '/lib/Crm.php';
exigirDesenvolvedor();
crmGarantirTabelas($pdo);

const CRM_MIDIA_TIPOS = [
    'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
    'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/aac' => 'aac', 'audio/amr' => 'amr',
    'video/mp4' => 'mp4', 'video/3gpp' => '3gp',
    'application/pdf' => 'pdf', 'text/plain' => 'txt',
    'application/msword' => 'doc', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    'application/vnd.ms-excel' => 'xls', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
];
const CRM_MIDIA_LIMITE = 100 * 1024 * 1024;

$stmt = $pdo->prepare("SELECT * FROM crm_mensagens WHERE id = ? AND tipo = 'midia'");
$stmt->execute([(int) ($_GET['m'] ?? 0)]);
$mensagem = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$mensagem) {
    http_response_code(404);
    exit('Arquivo não encontrado.');
}

$pastaCache = dirname(__DIR__) . '/crm-midia';
$arquivoCache = $pastaCache . '/' . (int) $mensagem['id'] . '.bin';
$conteudo = is_file($arquivoCache) ? file_get_contents($arquivoCache) : false;

if ($conteudo === false) {
    $config = crmConfig();
    $conteudo = null;

    if (!empty($mensagem['midia_id']) && crmWhatsappConfigurado()) {
        $url = metaWaUrlMidia($mensagem['midia_id']);
        $conteudo = $url !== null ? metaBaixarArquivo($url, $config['wa_token'], CRM_MIDIA_LIMITE) : null;
    } elseif (!empty($mensagem['midia_url'])) {
        $conteudo = metaBaixarArquivo($mensagem['midia_url'], null, CRM_MIDIA_LIMITE);
    }

    if ($conteudo === null) {
        http_response_code(404);
        exit('Não foi possível buscar o arquivo na Meta (pode ter expirado ou o CRM está em modo de teste).');
    }

    if ((is_dir($pastaCache) || @mkdir($pastaCache, 0750, true)) && is_writable($pastaCache)) {
        @file_put_contents($arquivoCache, $conteudo);
    }
}

// O tipo vem do conteúdo (não do que a Meta declarou) e precisa estar na lista.
$tipo = 'application/octet-stream';
if (class_exists('finfo')) {
    $detectado = (new finfo(FILEINFO_MIME_TYPE))->buffer($conteudo) ?: '';
    if (isset(CRM_MIDIA_TIPOS[$detectado])) {
        $tipo = $detectado;
    } elseif ($detectado === 'application/ogg' || $detectado === 'video/ogg') {
        $tipo = 'audio/ogg';
    }
} elseif (isset(CRM_MIDIA_TIPOS[strtolower((string) $mensagem['midia_mime'])])) {
    $tipo = strtolower((string) $mensagem['midia_mime']);
}

$exibivel = str_starts_with($tipo, 'image/') || str_starts_with($tipo, 'audio/') || str_starts_with($tipo, 'video/');
$extensao = CRM_MIDIA_TIPOS[$tipo] ?? 'bin';
$nome = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) ($mensagem['midia_nome'] ?: 'arquivo-' . $mensagem['id'] . '.' . $extensao));

header('Content-Type: ' . $tipo);
header('Content-Length: ' . strlen($conteudo));
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; media-src 'self'; sandbox");
header('Cache-Control: private, max-age=86400');
header('Content-Disposition: ' . ($exibivel && empty($_GET['baixar']) ? 'inline' : 'attachment') . '; filename="' . $nome . '"');
echo $conteudo;
