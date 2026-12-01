<?php
// Avisos do CRM com a aba fechada (Web Push). Chamado pelo crm.js (sino do CRM) e pelos Ajustes do CRM.
// - GET ?acao=chave: chave pública VAPID do site (o navegador precisa dela para se inscrever).
// - POST acao=inscrever (endpoint, p256dh, auth): grava este navegador para o funcionário logado.
// - POST acao=cancelar (endpoint): tira este navegador.
// - POST acao=testar: manda um aviso de teste para os aparelhos de quem está logado.
// - POST acao=remover (id): tira um aparelho da lista (Ajustes do CRM).
// Respostas em JSON. Regras e envio: lib/CrmPush.php.

require __DIR__ . '/auth.php';
require __DIR__ . '/../config.php';
require_once __DIR__ . '/lib/Crm.php';
exigirDesenvolvedor();
crmGarantirTabelas($pdo);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$funcionarioId = (int) $_SESSION['funcionario_id'];

function crmPushResponder(bool $ok, ?string $mensagem = null, array $extra = []): void
{
    echo json_encode(['ok' => $ok, 'mensagem' => $mensagem] + $extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (($_GET['acao'] ?? '') !== 'chave') {
        http_response_code(400);
        crmPushResponder(false, 'Ação desconhecida.');
    }
    $vapid = crmPushVapid($pdo);
    if ($vapid === null) {
        crmPushResponder(false, 'o servidor não conseguiu criar a chave de aviso');
    }
    crmPushResponder(true, null, ['chave' => $vapid['publica']]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    crmPushResponder(false, 'Método não aceito.');
}

verificarCsrf();
$acao = (string) ($_POST['acao'] ?? '');

if ($acao === 'inscrever') {
    $erro = crmPushInscrever($pdo, $funcionarioId, (string) ($_POST['endpoint'] ?? ''), (string) ($_POST['p256dh'] ?? ''),
        (string) ($_POST['auth'] ?? ''), crmPushNomeNavegador((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')));
    if ($erro !== null) {
        crmPushResponder(false, $erro);
    }
    // O "assunto" do VAPID é o endereço do site (a Apple recusa localhost). Guarda o da última inscrição.
    $base = crmUrlPublicaBase();
    if (str_starts_with($base, 'https://')) {
        $pdo->prepare('INSERT INTO crm_ajustes (chave, valor, atualizado_em) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor), atualizado_em = VALUES(atualizado_em)')
            ->execute(['push_assunto', $base, crmAgora()]);
    }
    crmPushResponder(true);
}

if ($acao === 'cancelar') {
    crmPushCancelar($pdo, (string) ($_POST['endpoint'] ?? ''), $funcionarioId);
    crmPushResponder(true);
}

if ($acao === 'remover') {
    $pdo->prepare('DELETE FROM crm_push WHERE id = ? AND funcionario_id = ?')->execute([(int) ($_POST['id'] ?? 0), $funcionarioId]);
    crmPushResponder(true, 'Aparelho removido.');
}

if ($acao === 'testar') {
    $inscricoes = crmPushInscricoes($pdo, $funcionarioId);
    if ($inscricoes === []) {
        crmPushResponder(false, 'Nenhum aparelho com aviso ligado. No CRM, clique no sino (no celular, abra o CRM no app instalado e clique no sino).');
    }
    $resultado = crmPushEnviar($pdo, $inscricoes, [
        'titulo' => 'Teste de aviso do CRM',
        'corpo' => 'Se você está vendo isto, os avisos de mensagem nova chegam mesmo com o CRM fechado.',
        'url' => 'crm.php',
        'tag' => 'crm-teste',
        'tipo' => 'teste',
    ]);
    crmPushResponder($resultado['enviados'] > 0,
        $resultado['enviados'] > 0
            ? 'Aviso de teste enviado para ' . $resultado['enviados'] . ' aparelho(s). Deve aparecer em alguns segundos.'
            : 'O serviço de aviso do navegador recusou. Desligue e ligue o sino de novo no aparelho.',
        $resultado);
}

http_response_code(400);
crmPushResponder(false, 'Ação desconhecida.');
