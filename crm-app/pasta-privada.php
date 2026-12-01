<?php
// Acha o config.php do site (o mesmo arquivo, com as mesmas credenciais do banco e chaves da Meta), que fica
// FORA da pasta pública, sem carregá-lo. Ordem de procura:
//   1. variável de ambiente CRM_CONFIG (caminho completo do config.php), se o servidor tiver;
//   2. duas pastas acima (app em public_html/crm  ->  config.php ao lado da public_html, onde o site já procura);
//   3. uma pasta acima (app numa pasta própria, ex.: domains/crm.SEU-DOMINIO/public_html -> config.php ao lado dela).
// A pasta do config.php vira a "pasta privada" do app (CRM_PASTA_PRIVADA): é ali, fora da pasta pública,
// que ficam as cópias das mídias (crm-midia/), como já era no site.

if (!defined('CRM_PASTA_PRIVADA')) {
    $caminhoConfigCrm = null;
    foreach ([(string) getenv('CRM_CONFIG'), dirname(__DIR__, 2) . '/config.php', dirname(__DIR__) . '/config.php'] as $candidatoConfigCrm) {
        if ($candidatoConfigCrm !== '' && is_file($candidatoConfigCrm)) {
            $caminhoConfigCrm = realpath($candidatoConfigCrm) ?: $candidatoConfigCrm;
            break;
        }
    }
    unset($candidatoConfigCrm);

    define('CRM_CONFIG_ARQUIVO', $caminhoConfigCrm ?? '');
    define('CRM_PASTA_PRIVADA', $caminhoConfigCrm !== null ? dirname($caminhoConfigCrm) : dirname(__DIR__, 2));
    unset($caminhoConfigCrm);
}
