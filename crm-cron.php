<?php
// Automações do CRM: lembrete das reservas, parabéns no dia do aniversário e a fila de envios em lote.
// Roda pelo Cron Job da Hostinger (hPanel > Avançado > Cron Jobs), a cada 15 minutos:
//     php /home/USUARIO/domains/SEU-DOMINIO/public_html/crm-cron.php
// (o caminho exato aparece em CRM: configurações > Automações). Só roda pela linha de comando:
// aberto pelo navegador responde 404. As automações começam desligadas: ligue em CRM: configurações.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/lib/Logger.php';
Logger::init();
require_once __DIR__ . '/lib/Historico.php';
require __DIR__ . '/../config.php';
require_once __DIR__ . '/lib/Crm.php';

@set_time_limit(120);

try {
    crmGarantirTabelas($pdo);
    $linhas = crmRodarAutomacoes($pdo, 50.0);
    echo '[' . crmAgora() . '] ' . implode(' ', $linhas) . PHP_EOL;
} catch (Throwable $e) {
    Logger::error('Falha no cron do CRM', ['action' => 'crm_cron_falhou', 'exception' => $e]);
    fwrite(STDERR, 'Falha no cron do CRM: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
