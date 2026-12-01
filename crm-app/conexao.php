<?php
// Conexão do app do CRM com o MESMO banco do site: carrega o config.php do site (achado por pasta-privada.php),
// que cria o $pdo. Inclua no topo das páginas, como o site faz com require __DIR__ . '/../config.php'.

require_once __DIR__ . '/versao.php';
require_once __DIR__ . '/pasta-privada.php';

if (CRM_CONFIG_ARQUIVO === '') {
    if (class_exists('Logger')) {
        Logger::fatal('config.php do CRM não encontrado', ['action' => 'crm_config_ausente']);
    }
    http_response_code(500);
    die('Configuração do CRM não encontrada. Veja a seção "App do CRM" do README.');
}

require CRM_CONFIG_ARQUIVO;

/**
 * Endereço de uma página do site de reservas (Dashboard, Reservas, Clientes), que agora é outro sistema.
 * Usa $SITE_URL do config.php (ex.: 'https://seudominio.com.br'). Vazio = null (o link não aparece).
 */
function crmUrlSite(string $caminho = ''): ?string
{
    $base = trim((string) ($GLOBALS['SITE_URL'] ?? ''));
    if ($base === '' || !preg_match('#^https?://#i', $base)) {
        return null;
    }

    return rtrim($base, '/') . '/' . ltrim($caminho, '/');
}
