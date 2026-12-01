<?php
// Webhook da Meta para o CRM (WhatsApp Cloud API, Messenger e Instagram).
// URL a cadastrar no painel da Meta: https://SEU-DOMINIO/webhook-meta.php
// - GET: verificação do webhook (hub.mode=subscribe + token de verificação igual a META_VERIFY_TOKEN).
// - POST: só aceita corpo assinado (X-Hub-Signature-256 com META_APP_SECRET). Responde 200 na hora,
//   guarda o evento bruto (o reenvio da Meta não duplica) e processa depois de responder.
// Não usa sessão nem login: quem chama é a Meta.

require_once __DIR__ . '/lib/Logger.php';
Logger::init();
require_once __DIR__ . '/lib/Historico.php'; // o "Confirmar" do lembrete grava no histórico de alterações
require __DIR__ . '/../config.php';
require_once __DIR__ . '/lib/Crm.php';

header('Content-Type: text/plain; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$config = crmConfig();

if ($metodo === 'GET') {
    // O PHP troca o ponto por sublinhado: hub.mode chega como hub_mode.
    $modo = (string) ($_GET['hub_mode'] ?? '');
    $token = (string) ($_GET['hub_verify_token'] ?? '');
    $desafio = (string) ($_GET['hub_challenge'] ?? '');

    if ($modo === 'subscribe' && $config['verify_token'] !== '' && hash_equals($config['verify_token'], $token)
        && preg_match('/^[A-Za-z0-9_\-]{1,200}$/', $desafio)) {
        Logger::audit('crm_webhook_verificado', []);
        echo $desafio;
        exit;
    }

    Logger::warn('Verificação do webhook da Meta recusada', ['action' => 'crm_webhook_verificacao_recusada']);
    http_response_code(403);
    echo 'Forbidden';
    exit;
}

if ($metodo !== 'POST') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit;
}

$tamanho = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($tamanho > CRM_LIMITE_CORPO_WEBHOOK) {
    http_response_code(413);
    exit;
}

$corpoBruto = (string) file_get_contents('php://input', false, null, 0, CRM_LIMITE_CORPO_WEBHOOK + 1);
if (strlen($corpoBruto) > CRM_LIMITE_CORPO_WEBHOOK) {
    http_response_code(413);
    exit;
}

if (!crmAssinaturaValida($corpoBruto, $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? null)) {
    Logger::warn('Webhook da Meta com assinatura inválida ou sem app secret configurado', [
        'action' => 'crm_webhook_assinatura_invalida',
        'app_secret_configurado' => $config['app_secret'] !== '',
    ]);
    http_response_code(403);
    echo 'Forbidden';
    exit;
}

$payload = json_decode($corpoBruto, true);
if (!is_array($payload)) {
    http_response_code(400);
    exit;
}

crmGarantirTabelas($pdo);
$eventoId = crmGuardarEvento($pdo, $corpoBruto, (string) ($payload['object'] ?? ''));

// Responde já: a Meta reenvia o que demora a ser confirmado.
http_response_code(200);
echo 'EVENT_RECEIVED';

if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} elseif (function_exists('litespeed_finish_request')) {
    litespeed_finish_request();
} else {
    @ob_end_flush();
    flush();
}

ignore_user_abort(true);

if ($eventoId !== null) {
    crmProcessarEventoGuardado($pdo, $eventoId);
}

if (random_int(1, 50) === 1) {
    crmLimparEventosAntigos($pdo);
}
