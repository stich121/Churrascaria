<?php
// Entrega um arquivo recebido no CRM (foto, áudio, vídeo ou documento), só para o desenvolvedor.
// O webhook do WhatsApp traz só o id do arquivo: aqui se pede a URL à Meta (com o token, que nunca
// vai ao navegador), baixa e guarda uma cópia em ../crm-midia/ (fora da public_html), porque a Meta
// apaga os arquivos depois de um tempo. Messenger e Instagram mandam a URL do arquivo direto.
// Arquivos enviados pelo CRM já ficam nessa pasta desde o envio (lib/CrmMidia.php).
// O navegador nunca executa o arquivo: tipo fixo da lista abaixo, nosniff, CSP que bloqueia tudo e
// documento sempre como download.

require __DIR__ . '/auth.php';
require __DIR__ . '/../config.php';
require_once __DIR__ . '/lib/Crm.php';
exigirDesenvolvedor();
crmGarantirTabelas($pdo);

$stmt = $pdo->prepare("SELECT m.*, c.conta AS conversa_conta FROM crm_mensagens m JOIN crm_conversas c ON c.id = m.conversa_id WHERE m.id = ? AND m.tipo = 'midia'");
$stmt->execute([(int) ($_GET['m'] ?? 0)]);
$mensagem = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$mensagem) {
    http_response_code(404);
    exit('Arquivo não encontrado.');
}

// Cópia local (lib/CrmMidia.php) ou, na primeira vez, baixado da Meta e guardado.
$conteudo = crmMidiaConteudo($mensagem);
if ($conteudo === null) {
    http_response_code(404);
    exit('Não foi possível buscar o arquivo na Meta (pode ter expirado ou o CRM está em modo de teste).');
}

// O tipo vem do conteúdo (não do que a Meta declarou) e precisa estar na lista.
$tipo = crmMidiaMime($conteudo, $mensagem['midia_tipo'] === 'audio') ?? 'application/octet-stream';
if ($tipo === 'application/octet-stream' && !class_exists('finfo') && isset(CRM_MIDIA_TIPOS[strtolower((string) $mensagem['midia_mime'])])) {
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
