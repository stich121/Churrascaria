<?php
// CRM da churrascaria: caixa única de WhatsApp (API oficial), Messenger e Instagram.
// Regras portadas do CRM do Projeto-X (apps/core-api/src/modules/conversations):
// - webhook assinado (X-Hub-Signature-256) e reenvio da Meta sem duplicar (hash do corpo e id da mensagem);
// - WhatsApp: texto livre até 24 h depois da última mensagem do cliente; depois, só modelo aprovado;
// - Messenger/Instagram: livre até 24 h; das 24 h aos 7 dias só uma pessoa, com a etiqueta HUMAN_AGENT;
//   depois, nada sai até o cliente escrever de novo;
// - descadastro: a mensagem inteira "SAIR", "PARAR", "STOP"... encerra e bloqueia novos envios;
// - nada de texto, telefone ou token vai para o log.
// Acesso às telas: só o desenvolvedor (exigirDesenvolvedor() em auth.php). O webhook é público,
// mas só aceita o que vier assinado com o app secret.
// Partes em arquivos próprios: ligação com reservas e clientes (CrmReservas.php), ajustes,
// horário de atendimento e automações (CrmAutomacao.php) e envios em lote (CrmEnvios.php).
// Este arquivo e os três rodam também sem o auth.php (webhook e cron): nada aqui depende de sessão.

require_once __DIR__ . '/MetaApi.php';
require_once __DIR__ . '/CrmReservas.php';
require_once __DIR__ . '/CrmAutomacao.php';
require_once __DIR__ . '/CrmEnvios.php';

const CRM_FUSO = 'America/Sao_Paulo';
const CRM_JANELA_SEGUNDOS = 86400;          // 24 horas
const CRM_HUMAN_AGENT_SEGUNDOS = 604800;    // 7 dias
const CRM_LIMITE_TEXTO_WHATSAPP = 4096;
const CRM_LIMITE_TEXTO_PAGINA = 2000;
const CRM_LIMITE_CORPO_WEBHOOK = 2097152;   // 2 MB
const CRM_VERSAO_BANCO = 2;                 // suba ao mudar tabelas: crmGarantirTabelas() atualiza sozinho
const CRM_AUTOR_AUTOMATICO = 'CRM (automático)';

const CRM_CANAIS = [
    'whatsapp' => 'WhatsApp',
    'messenger' => 'Messenger',
    'instagram' => 'Instagram',
];

const CRM_ICONES_CANAL = [
    'whatsapp' => 'fa-brands fa-whatsapp',
    'messenger' => 'fa-brands fa-facebook-messenger',
    'instagram' => 'fa-brands fa-instagram',
];

const CRM_CATEGORIAS_TEMPLATE = [
    'UTILITY' => 'Utilidade',
    'MARKETING' => 'Marketing',
    'AUTHENTICATION' => 'Autenticação',
];

const CRM_FRASES_DESCADASTRO = [
    'sair', 'parar', 'stop', 'descadastrar', 'sair da lista', 'parar de receber', 'parar mensagens',
    'nao quero mais receber', 'nao quero mais receber mensagens', 'nao quero receber mais mensagens',
];

const CRM_CONFIRMACAO_DESCADASTRO = 'Tudo certo: você não receberá mais mensagens por aqui. Se mudar de ideia, é só falar com a gente.';

// ── Configuração (vem do config.php, fora da public_html) ──────────────────────

function crmConfig(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }

    $texto = function (string $nome, string $padrao = ''): string {
        return isset($GLOBALS[$nome]) && is_string($GLOBALS[$nome]) ? trim($GLOBALS[$nome]) : $padrao;
    };
    $numero = function (string $nome, float $padrao): float {
        return isset($GLOBALS[$nome]) && is_numeric($GLOBALS[$nome]) ? (float) $GLOBALS[$nome] : $padrao;
    };

    // Só HTTPS; HTTP apenas para um simulador da Graph API rodando na própria máquina (testes).
    $base = rtrim($texto('META_GRAPH_BASE', 'https://graph.facebook.com'), '/');
    $partes = parse_url($base) ?: [];
    $hostLocal = in_array($partes['host'] ?? '', ['127.0.0.1', 'localhost'], true);
    if (($partes['scheme'] ?? '') !== 'https' && !(($partes['scheme'] ?? '') === 'http' && $hostLocal)) {
        $base = 'https://graph.facebook.com';
    }

    $versao = $texto('META_GRAPH_VERSION', 'v23.0');
    if (!preg_match('/^v\d{1,3}\.\d{1,2}$/', $versao)) {
        $versao = 'v23.0';
    }

    return $config = [
        'app_secret' => $texto('META_APP_SECRET'),
        'verify_token' => $texto('META_VERIFY_TOKEN'),
        'wa_phone_number_id' => $texto('WA_PHONE_NUMBER_ID'),
        'wa_waba_id' => $texto('WA_WABA_ID'),
        'wa_token' => $texto('WA_ACCESS_TOKEN'),
        'page_id' => $texto('META_PAGE_ID'),
        'page_token' => $texto('META_PAGE_TOKEN'),
        'ig_id' => $texto('META_IG_ID'),
        'graph_base' => $base,
        'graph_version' => $versao,
        'dolar' => $numero('CRM_DOLAR', 5.40),
        'iof' => $numero('CRM_IOF', 0.035),
        'preco_usd' => [
            'UTILITY' => $numero('CRM_PRECO_UTILIDADE_USD', 0.0068),
            'MARKETING' => $numero('CRM_PRECO_MARKETING_USD', 0.0625),
            'AUTHENTICATION' => $numero('CRM_PRECO_AUTENTICACAO_USD', 0.0068),
        ],
    ];
}

function crmWhatsappConfigurado(): bool
{
    $config = crmConfig();

    return $config['wa_phone_number_id'] !== '' && $config['wa_token'] !== '';
}

function crmPaginaConfigurada(): bool
{
    $config = crmConfig();

    return $config['page_id'] !== '' && $config['page_token'] !== '';
}

/** Mostra só o fim de um segredo (ex.: "••••a1b2"), para conferir sem expor. */
function crmMascarar(string $segredo): string
{
    if ($segredo === '') {
        return '';
    }

    return '••••' . (strlen($segredo) > 8 ? substr($segredo, -4) : '');
}

// ── Datas (sempre no horário de Brasília, como o histórico) ─────────────────────

function crmAgora(): string
{
    return (new DateTime('now', new DateTimeZone(CRM_FUSO)))->format('Y-m-d H:i:s');
}

function crmDeTimestamp($segundos): string
{
    $agora = time();
    $valor = is_numeric($segundos) ? (int) $segundos : $agora;
    // Fora de uma faixa razoável (8 dias para trás, 5 minutos para frente) vale o agora.
    if ($valor > $agora + 300 || $valor < $agora - 8 * 86400) {
        $valor = $agora;
    }

    return (new DateTime('@' . $valor))->setTimezone(new DateTimeZone(CRM_FUSO))->format('Y-m-d H:i:s');
}

function crmSegundosDesde(?string $dataHora): ?int
{
    if ($dataHora === null || $dataHora === '') {
        return null;
    }

    $fuso = new DateTimeZone(CRM_FUSO);

    return (new DateTime('now', $fuso))->getTimestamp() - (new DateTime($dataHora, $fuso))->getTimestamp();
}

function crmFormatarDataHora(?string $dataHora, bool $curta = false): string
{
    if ($dataHora === null || $dataHora === '') {
        return '---';
    }

    $fuso = new DateTimeZone(CRM_FUSO);
    $data = new DateTime($dataHora, $fuso);

    if ($curta) {
        $hoje = (new DateTime('now', $fuso))->format('Y-m-d');
        if ($data->format('Y-m-d') === $hoje) {
            return $data->format('H:i');
        }
        $ontem = (new DateTime('yesterday', $fuso))->format('Y-m-d');
        if ($data->format('Y-m-d') === $ontem) {
            return 'Ontem';
        }

        return $data->format('d/m/Y');
    }

    return $data->format('d/m/Y H:i');
}

// ── Textos e telefones ─────────────────────────────────────────────────────────

function crmSoDigitos(?string $texto): string
{
    return preg_replace('/\D+/', '', (string) $texto) ?? '';
}

/** Sem acento, sem pontuação e em minúsculas: "Sair!" e "SAIR" valem igual. */
function crmNormalizarTexto(string $texto): string
{
    $semAcento = strtr(mb_strtolower($texto, 'UTF-8'), [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n',
    ]);

    return trim(preg_replace('/[^a-z0-9]+/', ' ', $semAcento) ?? '');
}

function crmEhDescadastro(string $texto): bool
{
    return in_array(crmNormalizarTexto($texto), CRM_FRASES_DESCADASTRO, true);
}

/** Texto limpo de caracteres de controle (mantém quebras de linha) e cortado no limite. */
function crmLimparTexto(?string $texto, int $limite): string
{
    $limpo = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $texto) ?? '';

    return mb_substr(trim($limpo), 0, $limite, 'UTF-8');
}

/**
 * Telefone do WhatsApp (só dígitos, com DDI) no formato dos clientes: "(31) 98444-9047".
 * Número brasileiro de celular que chega sem o nono dígito (a Meta às vezes manda assim) ganha o 9.
 */
function crmTelefoneExibicao(string $digitos): string
{
    if (str_starts_with($digitos, '55') && (strlen($digitos) === 12 || strlen($digitos) === 13)) {
        $ddd = substr($digitos, 2, 2);
        $numero = substr($digitos, 4);
        if (strlen($numero) === 8 && in_array($numero[0], ['6', '7', '8', '9'], true)) {
            $numero = '9' . $numero;
        }

        return '(' . $ddd . ') ' . substr($numero, 0, -4) . '-' . substr($numero, -4);
    }

    return $digitos !== '' ? '+' . $digitos : '';
}

/**
 * Telefone digitado (com ou sem máscara) em dígitos com DDI. Sem DDI, assume Brasil (55); com "+" na
 * frente, o código do país já veio (ex.: +1 415..., que tem 11 dígitos como um celular de SP).
 * Devolve '' se não parecer um telefone.
 */
function crmTelefoneParaWhatsapp(string $digitado): string
{
    $digitos = crmSoDigitos($digitado);
    if (!str_starts_with(ltrim($digitado), '+') && (strlen($digitos) === 10 || strlen($digitos) === 11)) {
        $digitos = '55' . $digitos;
    }

    return preg_match('/^[1-9]\d{9,14}$/', $digitos) ? $digitos : '';
}

/** DDD + 8 últimos dígitos, a chave usada para achar o cliente (tolera o nono dígito). */
function crmChaveTelefone(string $digitos): ?string
{
    $digitos = crmSoDigitos($digitos);
    if (str_starts_with($digitos, '55') && strlen($digitos) >= 12) {
        $digitos = substr($digitos, 2);
    }
    if (strlen($digitos) < 10) {
        return null;
    }

    return substr($digitos, 0, 2) . substr($digitos, -8);
}

// ── Banco ───────────────────────────────────────────────────────────────────────

/** Só os dígitos de uma coluna de telefone, em SQL (tira parênteses, espaço, traço, + e ponto). */
function crmSqlDigitos(string $coluna): string
{
    return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE($coluna, '(', ''), ')', ''), ' ', ''), '-', ''), '+', ''), '.', '')";
}

/**
 * Cria e atualiza as tabelas do CRM (o mesmo SQL está no schema.sql). A versão do banco fica em
 * crm_ajustes: com o banco já atualizado, custa uma consulta só por requisição.
 */
function crmGarantirTabelas(PDO $pdo): void
{
    static $verificado = false;
    if ($verificado) {
        return;
    }

    try {
        $versao = (int) $pdo->query("SELECT valor FROM crm_ajustes WHERE chave = 'versao_banco'")->fetchColumn();
    } catch (PDOException $e) {
        $versao = 0; // crm_ajustes ainda não existe
    }

    if ($versao < CRM_VERSAO_BANCO) {
        crmCriarTabelas($pdo);
        $pdo->prepare(
            "INSERT INTO crm_ajustes (chave, valor, atualizado_em) VALUES ('versao_banco', ?, ?)
             ON DUPLICATE KEY UPDATE valor = VALUES(valor), atualizado_em = VALUES(atualizado_em)"
        )->execute([(string) CRM_VERSAO_BANCO, crmAgora()]);
    }

    $verificado = true;
}

/** Acrescenta uma coluna se ela ainda não existe (duas requisições ao mesmo tempo não quebram). */
function crmGarantirColuna(PDO $pdo, string $tabela, string $coluna, string $definicao): void
{
    if ($pdo->query("SHOW COLUMNS FROM `$tabela` LIKE " . $pdo->quote($coluna))->fetch()) {
        return;
    }

    try {
        $pdo->exec("ALTER TABLE `$tabela` ADD COLUMN `$coluna` $definicao");
    } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) !== 1060) { // 1060 = a coluna já existe
            throw $e;
        }
    }
}

function crmGarantirIndice(PDO $pdo, string $tabela, string $indice, string $colunas): void
{
    if ($pdo->query("SHOW INDEX FROM `$tabela` WHERE Key_name = " . $pdo->quote($indice))->fetch()) {
        return;
    }

    try {
        $pdo->exec("ALTER TABLE `$tabela` ADD INDEX `$indice` $colunas");
    } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) !== 1061) { // 1061 = o índice já existe
            throw $e;
        }
    }
}

function crmCriarTabelas(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_ajustes (
        chave VARCHAR(60) NOT NULL PRIMARY KEY,
        valor TEXT NULL,
        atualizado_em DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_conversas (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        canal VARCHAR(20) NOT NULL,
        contato_externo VARCHAR(64) NOT NULL,
        nome_contato VARCHAR(200) NOT NULL DEFAULT '',
        usuario_social VARCHAR(100) NULL,
        telefone VARCHAR(20) NULL,
        cliente_id INT UNSIGNED NULL,
        estado VARCHAR(20) NOT NULL DEFAULT 'aberta',
        responsavel_id INT UNSIGNED NULL,
        responsavel_nome VARCHAR(100) NULL,
        descadastrado TINYINT(1) NOT NULL DEFAULT 0,
        descadastrado_em DATETIME NULL,
        nao_lidas INT UNSIGNED NOT NULL DEFAULT 0,
        ultima_msg_cliente_em DATETIME NULL,
        ultima_msg_equipe_em DATETIME NULL,
        ultima_msg_em DATETIME NULL,
        ultima_msg_previa VARCHAR(200) NOT NULL DEFAULT '',
        aviso_ausencia_em DATETIME NULL,
        criado_em DATETIME NOT NULL,
        UNIQUE KEY uq_crm_conversa_contato (canal, contato_externo),
        KEY idx_crm_conversa_ultima (ultima_msg_em),
        KEY idx_crm_conversa_cliente (cliente_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_mensagens (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        conversa_id INT UNSIGNED NOT NULL,
        direcao VARCHAR(10) NOT NULL,
        tipo VARCHAR(20) NOT NULL,
        corpo TEXT NULL,
        meta_id VARCHAR(500) NULL,
        meta_id_hash CHAR(64) NULL,
        status VARCHAR(20) NOT NULL DEFAULT '',
        erro VARCHAR(255) NULL,
        midia_tipo VARCHAR(20) NULL,
        midia_id VARCHAR(200) NULL,
        midia_url TEXT NULL,
        midia_mime VARCHAR(120) NULL,
        midia_nome VARCHAR(200) NULL,
        template_nome VARCHAR(120) NULL,
        template_categoria VARCHAR(30) NULL,
        botoes TEXT NULL,
        cobravel TINYINT(1) NOT NULL DEFAULT 0,
        human_agent TINYINT(1) NOT NULL DEFAULT 0,
        fora_do_sistema TINYINT(1) NOT NULL DEFAULT 0,
        automatica TINYINT(1) NOT NULL DEFAULT 0,
        reserva_id INT UNSIGNED NULL,
        autor_id INT UNSIGNED NULL,
        autor_nome VARCHAR(100) NULL,
        criado_em DATETIME NOT NULL,
        atualizado_em DATETIME NULL,
        UNIQUE KEY uq_crm_mensagem_meta (meta_id_hash),
        KEY idx_crm_mensagem_conversa (conversa_id, id),
        KEY idx_crm_mensagem_criado (criado_em),
        KEY idx_crm_mensagem_reserva (reserva_id),
        CONSTRAINT fk_crm_mensagem_conversa FOREIGN KEY (conversa_id) REFERENCES crm_conversas(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_eventos (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        recebido_em DATETIME NOT NULL,
        corpo_hash CHAR(64) NOT NULL,
        objeto VARCHAR(40) NOT NULL DEFAULT '',
        corpo MEDIUMTEXT NOT NULL,
        processado_em DATETIME NULL,
        erro VARCHAR(255) NULL,
        tentativas TINYINT UNSIGNED NOT NULL DEFAULT 0,
        UNIQUE KEY uq_crm_evento_hash (corpo_hash),
        KEY idx_crm_evento_recebido (recebido_em)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_templates (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        nome VARCHAR(120) NOT NULL,
        idioma VARCHAR(15) NOT NULL,
        categoria VARCHAR(30) NOT NULL DEFAULT '',
        status VARCHAR(30) NOT NULL DEFAULT '',
        corpo TEXT NULL,
        variaveis TINYINT UNSIGNED NOT NULL DEFAULT 0,
        botoes TEXT NULL,
        mapa_variaveis TEXT NULL,
        suportado TINYINT(1) NOT NULL DEFAULT 0,
        motivo VARCHAR(120) NULL,
        exemplo TINYINT(1) NOT NULL DEFAULT 0,
        sincronizado_em DATETIME NOT NULL,
        UNIQUE KEY uq_crm_template (nome, idioma)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_etiquetas (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        nome VARCHAR(40) NOT NULL,
        cor VARCHAR(7) NOT NULL DEFAULT '#8b2e2e',
        UNIQUE KEY uq_crm_etiqueta_nome (nome)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_conversa_etiquetas (
        conversa_id INT UNSIGNED NOT NULL,
        etiqueta_id INT UNSIGNED NOT NULL,
        PRIMARY KEY (conversa_id, etiqueta_id),
        CONSTRAINT fk_crm_ce_conversa FOREIGN KEY (conversa_id) REFERENCES crm_conversas(id) ON DELETE CASCADE,
        CONSTRAINT fk_crm_ce_etiqueta FOREIGN KEY (etiqueta_id) REFERENCES crm_etiquetas(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_respostas_rapidas (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        atalho VARCHAR(30) NOT NULL,
        texto TEXT NOT NULL,
        criado_em DATETIME NOT NULL,
        UNIQUE KEY uq_crm_resposta_atalho (atalho)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Envios em lote (lembretes, parabéns e campanhas): o lote e uma linha por destinatário.
    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_lotes (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        tipo VARCHAR(20) NOT NULL,
        descricao VARCHAR(200) NOT NULL DEFAULT '',
        template_id INT UNSIGNED NULL,
        template_nome VARCHAR(120) NULL,
        template_categoria VARCHAR(30) NULL,
        total INT UNSIGNED NOT NULL DEFAULT 0,
        automatico TINYINT(1) NOT NULL DEFAULT 0,
        criado_por_id INT UNSIGNED NULL,
        criado_por_nome VARCHAR(100) NULL,
        criado_em DATETIME NOT NULL,
        KEY idx_crm_lote_criado (criado_em)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // chave: impede mandar duas vezes a mesma coisa (ex.: lembrete:reserva:55:2026-12-06). Campanha fica sem chave.
    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_envios (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        lote_id INT UNSIGNED NOT NULL,
        tipo VARCHAR(20) NOT NULL,
        chave VARCHAR(120) NULL,
        cliente_id INT UNSIGNED NULL,
        reserva_id INT UNSIGNED NULL,
        nome VARCHAR(100) NOT NULL DEFAULT '',
        telefone VARCHAR(20) NOT NULL,
        variaveis TEXT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'pendente',
        erro VARCHAR(255) NULL,
        conversa_id INT UNSIGNED NULL,
        mensagem_id INT UNSIGNED NULL,
        criado_em DATETIME NOT NULL,
        tentado_em DATETIME NULL,
        enviado_em DATETIME NULL,
        UNIQUE KEY uq_crm_envio_chave (chave),
        KEY idx_crm_envio_lote (lote_id, status),
        KEY idx_crm_envio_status (status),
        KEY idx_crm_envio_reserva (reserva_id),
        KEY idx_crm_envio_cliente (cliente_id),
        CONSTRAINT fk_crm_envio_lote FOREIGN KEY (lote_id) REFERENCES crm_lotes(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Versão 2 (01/12/2026): colunas novas nas tabelas que já existiam na versão 1.
    crmGarantirColuna($pdo, 'crm_conversas', 'ultima_msg_equipe_em', 'DATETIME NULL AFTER ultima_msg_cliente_em');
    crmGarantirColuna($pdo, 'crm_conversas', 'aviso_ausencia_em', 'DATETIME NULL');
    crmGarantirColuna($pdo, 'crm_mensagens', 'botoes', 'TEXT NULL');
    crmGarantirColuna($pdo, 'crm_mensagens', 'automatica', 'TINYINT(1) NOT NULL DEFAULT 0');
    crmGarantirColuna($pdo, 'crm_mensagens', 'reserva_id', 'INT UNSIGNED NULL');
    crmGarantirIndice($pdo, 'crm_mensagens', 'idx_crm_mensagem_reserva', '(reserva_id)');
    crmGarantirColuna($pdo, 'crm_templates', 'botoes', 'TEXT NULL');
    crmGarantirColuna($pdo, 'crm_templates', 'mapa_variaveis', 'TEXT NULL');
    crmGarantirColuna($pdo, 'crm_templates', 'exemplo', 'TINYINT(1) NOT NULL DEFAULT 0');

    // Conversas da versão 1: a última resposta da equipe sai das mensagens já gravadas.
    $pdo->exec(
        "UPDATE crm_conversas c SET ultima_msg_equipe_em = (
            SELECT MAX(m.criado_em) FROM crm_mensagens m
            WHERE m.conversa_id = c.id AND m.direcao = 'saida' AND m.status <> 'falhou'
         ) WHERE c.ultima_msg_equipe_em IS NULL"
    );
}

function crmBuscarConversa(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM crm_conversas WHERE id = ?');
    $stmt->execute([$id]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Cliente da tabela clientes com o mesmo telefone (DDD + 8 últimos dígitos). */
function crmBuscarClientePorTelefone(PDO $pdo, string $digitos): ?array
{
    $chave = crmChaveTelefone($digitos);
    if ($chave === null) {
        return null;
    }

    try {
        $stmt = $pdo->prepare('SELECT * FROM clientes WHERE RIGHT(' . crmSqlDigitos('telefone') . ', 8) = ?');
        $stmt->execute([substr($chave, -8)]);
    } catch (PDOException $e) {
        return null; // tabela clientes ainda não existe
    }

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $cliente) {
        if (crmChaveTelefone((string) $cliente['telefone']) === $chave) {
            return $cliente;
        }
    }

    return null;
}

/** Todos os clientes indexados pela chave do telefone (DDD + 8 dígitos). Lido uma vez por requisição. */
function crmMapaClientesPorChave(PDO $pdo, bool $recarregar = false): array
{
    static $mapa = null;
    if ($mapa !== null && !$recarregar) {
        return $mapa;
    }

    $mapa = [];
    try {
        $linhas = $pdo->query('SELECT * FROM clientes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return $mapa;
    }

    foreach ($linhas as $cliente) {
        $chave = crmChaveTelefone((string) $cliente['telefone']);
        if ($chave !== null && !isset($mapa[$chave])) {
            $mapa[$chave] = $cliente;
        }
    }

    return $mapa;
}

/** A conversa do WhatsApp de um telefone (com ou sem o nono dígito, com ou sem DDI). */
function crmConversaPorTelefone(PDO $pdo, string $telefone): ?array
{
    $chave = crmChaveTelefone($telefone);
    if ($chave === null) {
        return null;
    }

    $stmt = $pdo->prepare("SELECT * FROM crm_conversas WHERE canal = 'whatsapp' AND RIGHT(contato_externo, 8) = ? ORDER BY ultima_msg_em DESC");
    $stmt->execute([substr($chave, -8)]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $conversa) {
        if (crmChaveTelefone((string) $conversa['contato_externo']) === $chave) {
            return $conversa;
        }
    }

    return null;
}

/**
 * Liga ao cliente as conversas do WhatsApp que ainda estão sem cliente, quando já existe um cadastro com
 * o mesmo telefone (ex.: o cliente foi cadastrado numa reserva depois de escrever). Devolve quantas ligou.
 */
function crmVincularPendentes(PDO $pdo): int
{
    $conversas = $pdo->query("SELECT id, contato_externo FROM crm_conversas WHERE canal = 'whatsapp' AND cliente_id IS NULL ORDER BY id DESC LIMIT 500")
        ->fetchAll(PDO::FETCH_ASSOC);
    if ($conversas === []) {
        return 0;
    }

    $clientes = crmMapaClientesPorChave($pdo);
    $ligar = $pdo->prepare('UPDATE crm_conversas SET cliente_id = ? WHERE id = ? AND cliente_id IS NULL');
    $ligadas = 0;

    foreach ($conversas as $conversa) {
        $cliente = $clientes[crmChaveTelefone((string) $conversa['contato_externo'])] ?? null;
        if ($cliente === null) {
            continue;
        }
        $ligar->execute([(int) $cliente['id'], (int) $conversa['id']]);
        if ($ligar->rowCount() > 0) {
            $ligadas++;
            crmMensagemSistema($pdo, ['id' => (int) $conversa['id'], 'canal' => 'whatsapp'], 'Conversa ligada sozinha ao cliente ' . $cliente['nome'] . ' (mesmo telefone do cadastro).');
        }
    }

    return $ligadas;
}

function crmBuscarCliente(PDO $pdo, ?int $id): ?array
{
    if (!$id) {
        return null;
    }

    try {
        $stmt = $pdo->prepare('SELECT * FROM clientes WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

/**
 * A conversa de um contato num canal (uma por pessoa e canal; ela reabre quando a pessoa volta).
 * Na primeira vez, no WhatsApp, já liga ao cliente cadastrado com o mesmo telefone.
 */
function crmObterConversa(PDO $pdo, string $canal, string $externo, ?string $nomePerfil = null): array
{
    $stmt = $pdo->prepare('SELECT * FROM crm_conversas WHERE canal = ? AND contato_externo = ?');
    $stmt->execute([$canal, $externo]);
    $conversa = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($conversa) {
        if ($nomePerfil !== null && $nomePerfil !== '' && $conversa['nome_contato'] === '') {
            $pdo->prepare('UPDATE crm_conversas SET nome_contato = ? WHERE id = ?')->execute([$nomePerfil, $conversa['id']]);
            $conversa['nome_contato'] = $nomePerfil;
        }

        return $conversa;
    }

    $telefone = null;
    $clienteId = null;
    $nome = $nomePerfil ?? '';

    if ($canal === 'whatsapp') {
        $telefone = crmTelefoneExibicao($externo);
        $cliente = crmBuscarClientePorTelefone($pdo, $externo);
        if ($cliente !== null) {
            $clienteId = (int) $cliente['id'];
            $nome = $nome !== '' ? $nome : (string) $cliente['nome'];
        }
    }

    $agora = crmAgora();
    $pdo->prepare(
        'INSERT IGNORE INTO crm_conversas (canal, contato_externo, nome_contato, telefone, cliente_id, estado, criado_em, ultima_msg_em)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$canal, $externo, mb_substr($nome, 0, 200, 'UTF-8'), $telefone, $clienteId, 'aberta', $agora, $agora]);

    $stmt->execute([$canal, $externo]);

    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function crmHashMetaId(string $canal, string $metaId): string
{
    return hash('sha256', $canal . '|' . $metaId);
}

function crmMensagemJaExiste(PDO $pdo, string $canal, string $metaId): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM crm_mensagens WHERE meta_id_hash = ?');
    $stmt->execute([crmHashMetaId($canal, $metaId)]);

    return (bool) $stmt->fetchColumn();
}

/** Grava uma mensagem e atualiza a prévia da conversa. Devolve o id da mensagem. */
function crmInserirMensagem(PDO $pdo, array $conversa, array $dados): int
{
    $agora = $dados['criado_em'] ?? crmAgora();
    $metaId = $dados['meta_id'] ?? null;

    $pdo->prepare(
        'INSERT INTO crm_mensagens (conversa_id, direcao, tipo, corpo, meta_id, meta_id_hash, status, erro, midia_tipo, midia_id,
            midia_url, midia_mime, midia_nome, template_nome, template_categoria, botoes, cobravel, human_agent, fora_do_sistema,
            automatica, reserva_id, autor_id, autor_nome, criado_em, atualizado_em)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $conversa['id'],
        $dados['direcao'],
        $dados['tipo'],
        $dados['corpo'] ?? null,
        $metaId,
        $metaId !== null ? crmHashMetaId($conversa['canal'], $metaId) : null,
        $dados['status'] ?? '',
        $dados['erro'] ?? null,
        $dados['midia_tipo'] ?? null,
        $dados['midia_id'] ?? null,
        $dados['midia_url'] ?? null,
        $dados['midia_mime'] ?? null,
        $dados['midia_nome'] ?? null,
        $dados['template_nome'] ?? null,
        $dados['template_categoria'] ?? null,
        $dados['botoes'] ?? null,
        !empty($dados['cobravel']) ? 1 : 0,
        !empty($dados['human_agent']) ? 1 : 0,
        !empty($dados['fora_do_sistema']) ? 1 : 0,
        !empty($dados['automatica']) ? 1 : 0,
        !empty($dados['reserva_id']) ? (int) $dados['reserva_id'] : null,
        $dados['autor_id'] ?? null,
        $dados['autor_nome'] ?? null,
        $agora,
        $agora,
    ]);
    $id = (int) $pdo->lastInsertId();

    // Nota interna e aviso do sistema não mexem na prévia nem na ordem da lista.
    if (in_array($dados['tipo'], ['nota', 'sistema'], true)) {
        return $id;
    }

    $previa = crmPreviaMensagem($dados);
    if ($dados['direcao'] === 'entrada') {
        $pdo->prepare(
            "UPDATE crm_conversas SET ultima_msg_em = ?, ultima_msg_previa = ?, nao_lidas = nao_lidas + 1,
                ultima_msg_cliente_em = GREATEST(COALESCE(ultima_msg_cliente_em, '1970-01-01'), ?),
                estado = 'aberta'
             WHERE id = ?"
        )->execute([$agora, $previa, $agora, $conversa['id']]);
    } elseif (empty($dados['automatica']) && ($dados['status'] ?? '') !== 'falhou') {
        // Resposta de uma pessoa (pelo CRM ou pelo celular/caixa da Meta): o cliente deixa de estar "aguardando".
        $pdo->prepare(
            "UPDATE crm_conversas SET ultima_msg_em = ?, ultima_msg_previa = ?,
                ultima_msg_equipe_em = GREATEST(COALESCE(ultima_msg_equipe_em, '1970-01-01'), ?)
             WHERE id = ?"
        )->execute([$agora, $previa, $agora, $conversa['id']]);
    } else {
        // Mensagem automática (fora do horário, confirmação...) ou que falhou: não conta como resposta da equipe.
        $pdo->prepare('UPDATE crm_conversas SET ultima_msg_em = ?, ultima_msg_previa = ? WHERE id = ?')
            ->execute([$agora, $previa, $conversa['id']]);
    }

    return $id;
}

function crmPreviaMensagem(array $dados): string
{
    $rotulosMidia = ['image' => 'Imagem', 'audio' => 'Áudio', 'video' => 'Vídeo', 'document' => 'Documento', 'file' => 'Arquivo'];
    $corpo = trim((string) ($dados['corpo'] ?? ''));
    $prefixo = $dados['direcao'] === 'saida' ? 'Você: ' : '';

    if ($dados['tipo'] === 'midia') {
        $rotulo = $rotulosMidia[$dados['midia_tipo'] ?? ''] ?? 'Arquivo';
        $corpo = $corpo !== '' ? $rotulo . ' · ' . $corpo : $rotulo;
    } elseif ($dados['tipo'] === 'nao_suportada') {
        $corpo = 'Mensagem não suportada';
    }

    return mb_substr($prefixo . preg_replace('/\s+/', ' ', $corpo), 0, 200, 'UTF-8');
}

function crmMensagemSistema(PDO $pdo, array $conversa, string $texto): void
{
    crmInserirMensagem($pdo, $conversa, ['direcao' => 'interna', 'tipo' => 'sistema', 'corpo' => $texto]);
}

// ── Janela de resposta ──────────────────────────────────────────────────────────

/**
 * Situação da janela da conversa:
 * - 'aberta': texto livre (até 24 h da última mensagem do cliente);
 * - 'human_agent': Messenger/Instagram entre 24 h e 7 dias, só pessoa, com a etiqueta HUMAN_AGENT;
 * - 'fechada': WhatsApp só por modelo; Messenger/Instagram, nada sai.
 * Devolve ['estado' => ..., 'ate' => 'Y-m-d H:i:s'|null].
 */
function crmJanela(array $conversa): array
{
    $ultima = $conversa['ultima_msg_cliente_em'] ?? null;
    $decorrido = crmSegundosDesde($ultima);
    if ($decorrido === null) {
        return ['estado' => 'fechada', 'ate' => null];
    }

    $fuso = new DateTimeZone(CRM_FUSO);
    $base = new DateTime($ultima, $fuso);

    if ($decorrido < CRM_JANELA_SEGUNDOS) {
        return ['estado' => 'aberta', 'ate' => (clone $base)->modify('+' . CRM_JANELA_SEGUNDOS . ' seconds')->format('Y-m-d H:i:s')];
    }

    if ($conversa['canal'] !== 'whatsapp' && $decorrido < CRM_HUMAN_AGENT_SEGUNDOS) {
        return ['estado' => 'human_agent', 'ate' => (clone $base)->modify('+' . CRM_HUMAN_AGENT_SEGUNDOS . ' seconds')->format('Y-m-d H:i:s')];
    }

    return ['estado' => 'fechada', 'ate' => null];
}

// ── Envio ───────────────────────────────────────────────────────────────────────

/**
 * Envia texto livre na conversa, respeitando a janela e o descadastro.
 * $autor = ['id' => ?int, 'nome' => string]. $opcoes: 'automatica' (resposta do próprio CRM, não conta como
 * resposta da equipe), 'mesmo_descadastrado' (só a confirmação do descadastro) e 'reserva_id'.
 * Devolve ['ok' => bool, 'erro' => ?string, 'mensagem_id' => ?int, 'codigo' => ?int].
 */
function crmEnviarTexto(PDO $pdo, array $conversa, string $texto, array $autor, array $opcoes = []): array
{
    $limite = $conversa['canal'] === 'whatsapp' ? CRM_LIMITE_TEXTO_WHATSAPP : CRM_LIMITE_TEXTO_PAGINA;
    $texto = crmLimparTexto($texto, 100000);

    if ($texto === '') {
        return ['ok' => false, 'erro' => 'Escreva a mensagem.', 'mensagem_id' => null, 'codigo' => null];
    }
    if (mb_strlen($texto, 'UTF-8') > $limite) {
        return ['ok' => false, 'erro' => 'A mensagem passou de ' . $limite . ' caracteres.', 'mensagem_id' => null, 'codigo' => null];
    }
    if (!empty($conversa['descadastrado']) && empty($opcoes['mesmo_descadastrado'])) {
        return ['ok' => false, 'erro' => 'Este contato pediu para não receber mensagens.', 'mensagem_id' => null, 'codigo' => null];
    }

    $janela = crmJanela($conversa);
    if ($janela['estado'] === 'fechada') {
        return ['ok' => false, 'erro' => $conversa['canal'] === 'whatsapp'
            ? 'Passou o prazo de 24 horas: envie um modelo aprovado.'
            : 'Passou o prazo de 7 dias: só dá para responder quando a pessoa escrever de novo.', 'mensagem_id' => null, 'codigo' => null];
    }

    // HUMAN_AGENT só vale para resposta de uma pessoa: mensagem automática depois das 24 h não sai.
    $humanAgent = $janela['estado'] === 'human_agent';
    if ($humanAgent && !empty($opcoes['automatica'])) {
        return ['ok' => false, 'erro' => 'Mensagem automática só sai dentro das 24 horas.', 'mensagem_id' => null, 'codigo' => null];
    }

    if ($conversa['canal'] === 'whatsapp') {
        $resultado = metaWaEnviarTexto($conversa['contato_externo'], $texto);
    } else {
        $resultado = metaPaginaEnviarTexto($conversa['contato_externo'], $texto, $humanAgent);
    }

    $mensagemId = crmInserirMensagem($pdo, $conversa, [
        'direcao' => 'saida',
        'tipo' => 'texto',
        'corpo' => $texto,
        'meta_id' => $resultado['ok'] && !$resultado['simulado'] ? $resultado['id'] : null,
        'status' => $resultado['ok'] ? ($resultado['simulado'] ? 'simulada' : 'enviada') : 'falhou',
        'erro' => $resultado['erro'],
        'human_agent' => $humanAgent,
        'automatica' => !empty($opcoes['automatica']),
        'reserva_id' => $opcoes['reserva_id'] ?? null,
        'autor_id' => $autor['id'] ?? null,
        'autor_nome' => $autor['nome'] ?? null,
    ]);

    Logger::audit('crm_mensagem_enviada', [
        'conversa_id' => (int) $conversa['id'],
        'canal' => $conversa['canal'],
        'ok' => $resultado['ok'],
        'simulado' => $resultado['simulado'],
        'automatica' => !empty($opcoes['automatica']),
    ]);

    return ['ok' => $resultado['ok'], 'erro' => $resultado['erro'], 'mensagem_id' => $mensagemId, 'codigo' => $resultado['codigo'] ?? null];
}

function crmBuscarTemplate(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM crm_templates WHERE id = ?');
    $stmt->execute([$id]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** O texto do modelo com as variáveis {{1}}, {{2}}... no lugar. */
function crmRenderizarTemplate(string $corpo, array $variaveis): string
{
    return preg_replace_callback('/\{\{\s*(\d+)\s*\}\}/', function ($m) use ($variaveis) {
        $indice = (int) $m[1] - 1;

        return array_key_exists($indice, $variaveis) ? $variaveis[$indice] : $m[0];
    }, $corpo) ?? $corpo;
}

/**
 * Variável de modelo do WhatsApp: a Meta recusa (erro 132018) quebra de linha, tabulação e mais de
 * 4 espaços seguidos dentro de uma variável.
 */
function crmVariavelTemplate(string $valor): string
{
    $valor = preg_replace('/[\r\n\t]+/u', ' ', $valor) ?? '';
    $valor = preg_replace('/ {4,}/', '   ', $valor) ?? '';

    return crmLimparTexto($valor, 300);
}

/** Botões do modelo: [['tipo' => 'QUICK_REPLY'|'URL'|'PHONE_NUMBER', 'texto' => ...], ...]. */
function crmBotoesTemplate(array $template): array
{
    $botoes = json_decode((string) ($template['botoes'] ?? ''), true);

    return is_array($botoes) ? array_values(array_filter($botoes, 'is_array')) : [];
}

/**
 * Envia um modelo aprovado (só WhatsApp). Serve para puxar conversa, responder depois de 24 h, lembrar
 * a reserva e dar parabéns. $opcoes: 'reserva_id' (liga a mensagem à reserva e põe o id nos botões de
 * resposta rápida, para o "Confirmar" do cliente confirmar a reserva certa) e 'automatica'.
 * Devolve ['ok' => bool, 'erro' => ?string, 'mensagem_id' => ?int, 'codigo' => ?int, 'limite' => bool].
 */
function crmEnviarTemplate(PDO $pdo, array $conversa, array $template, array $variaveis, array $autor, array $opcoes = []): array
{
    $falha = fn (string $erro) => ['ok' => false, 'erro' => $erro, 'mensagem_id' => null, 'codigo' => null, 'limite' => false];

    if ($conversa['canal'] !== 'whatsapp') {
        return $falha('Modelos existem só no WhatsApp.');
    }
    if (!empty($conversa['descadastrado'])) {
        return $falha('Este contato pediu para não receber mensagens.');
    }
    if ($template['status'] !== 'APPROVED' || empty($template['suportado'])) {
        return $falha('Este modelo não está aprovado ou não é suportado pelo CRM.');
    }
    if (!empty($template['exemplo']) && crmWhatsappConfigurado()) {
        return $falha('Este é um modelo de exemplo, só para o modo de teste. Crie o modelo na Meta e clique em "Sincronizar modelos".');
    }

    $variaveis = array_map(fn ($v) => crmVariavelTemplate((string) $v), array_values($variaveis));
    $quantidade = (int) $template['variaveis'];
    if (count($variaveis) < $quantidade || in_array('', array_slice($variaveis, 0, $quantidade), true)) {
        return $falha('Preencha todas as variáveis do modelo.');
    }
    $variaveis = array_slice($variaveis, 0, $quantidade);

    // Modelo de utilidade dentro da janela de 24 h não é cobrado pela Meta.
    $janela = crmJanela($conversa);
    $cobravel = !($template['categoria'] === 'UTILITY' && $janela['estado'] === 'aberta');

    $reservaId = !empty($opcoes['reserva_id']) ? (int) $opcoes['reserva_id'] : null;
    $botoes = crmBotoesTemplate($template);
    $payloads = [];
    if ($reservaId !== null) {
        foreach ($botoes as $indice => $botao) {
            if (($botao['tipo'] ?? '') === 'QUICK_REPLY') {
                $payloads[$indice] = 'crm:reserva:' . $reservaId . ':' . $indice;
            }
        }
    }

    $resultado = metaWaEnviarTemplate($conversa['contato_externo'], $template['nome'], $template['idioma'], $variaveis, $payloads);

    $mensagemId = crmInserirMensagem($pdo, $conversa, [
        'direcao' => 'saida',
        'tipo' => 'template',
        'corpo' => crmRenderizarTemplate((string) $template['corpo'], $variaveis),
        'meta_id' => $resultado['ok'] && !$resultado['simulado'] ? $resultado['id'] : null,
        'status' => $resultado['ok'] ? ($resultado['simulado'] ? 'simulada' : 'enviada') : 'falhou',
        'erro' => $resultado['erro'],
        'template_nome' => $template['nome'],
        'template_categoria' => $template['categoria'],
        'botoes' => $botoes !== [] ? json_encode($botoes, JSON_UNESCAPED_UNICODE) : null,
        'cobravel' => $resultado['ok'] && !$resultado['simulado'] && $cobravel,
        'automatica' => !empty($opcoes['automatica']),
        'reserva_id' => $reservaId,
        'autor_id' => $autor['id'] ?? null,
        'autor_nome' => $autor['nome'] ?? null,
    ]);

    Logger::audit('crm_template_enviado', [
        'conversa_id' => (int) $conversa['id'],
        'template' => $template['nome'],
        'ok' => $resultado['ok'],
        'simulado' => $resultado['simulado'],
        'reserva_id' => $reservaId,
        'automatica' => !empty($opcoes['automatica']),
    ]);

    return [
        'ok' => $resultado['ok'],
        'erro' => $resultado['erro'],
        'mensagem_id' => $mensagemId,
        'codigo' => $resultado['codigo'] ?? null,
        'limite' => metaErroDeLimite($resultado),
    ];
}

/**
 * Analisa os componentes de um modelo da Meta (mesmas regras de shared/whatsapp/templates.ts).
 * Botões de resposta rápida, de link fixo e de telefone são aceitos (o "Confirmar" do lembrete é um).
 */
function crmAnalisarTemplate(array $componentes): array
{
    $corpo = '';
    $motivo = null;
    $botoes = [];

    foreach ($componentes as $componente) {
        $tipo = strtoupper((string) ($componente['type'] ?? ''));
        if ($tipo === 'BODY') {
            $corpo = (string) ($componente['text'] ?? '');
        } elseif ($tipo === 'HEADER') {
            $formato = strtoupper((string) ($componente['format'] ?? 'TEXT'));
            if ($formato !== 'TEXT') {
                $motivo = $motivo ?? 'Usa cabeçalho de mídia.';
            } elseif (preg_match('/\{\{/', (string) ($componente['text'] ?? ''))) {
                $motivo = $motivo ?? 'Usa variável no cabeçalho.';
            }
        } elseif ($tipo === 'BUTTONS') {
            foreach ($componente['buttons'] ?? [] as $botao) {
                $tipoBotao = strtoupper((string) ($botao['type'] ?? ''));
                $botoes[] = ['tipo' => mb_substr($tipoBotao, 0, 20), 'texto' => mb_substr((string) ($botao['text'] ?? ''), 0, 40)];
                if (preg_match('/\{\{/', (string) ($botao['url'] ?? ''))) {
                    $motivo = $motivo ?? 'Usa botão com link dinâmico.';
                } elseif ($tipoBotao === 'COPY_CODE') {
                    $motivo = $motivo ?? 'Usa botão de código.';
                } elseif (!in_array($tipoBotao, ['QUICK_REPLY', 'URL', 'PHONE_NUMBER'], true)) {
                    $motivo = $motivo ?? 'Usa botão do tipo ' . mb_substr($tipoBotao, 0, 20) . '.';
                }
            }
        }
    }

    preg_match_all('/\{\{\s*(\w+)\s*\}\}/', $corpo, $marcadores);
    $nomes = $marcadores[1];
    $numericos = array_map('intval', array_filter($nomes, fn ($n) => ctype_digit($n)));
    $variaveis = $numericos === [] ? 0 : max($numericos);

    if ($corpo === '') {
        $motivo = 'Sem corpo de texto.';
    } elseif (count($numericos) !== count($nomes)) {
        $motivo = 'Usa variáveis nomeadas.';
    } elseif ($variaveis > 10) {
        $motivo = 'Tem variáveis demais.';
    } else {
        for ($i = 1; $i <= $variaveis; $i++) {
            if (!in_array($i, $numericos, true)) {
                $motivo = 'Variáveis fora de ordem.';
                break;
            }
        }
    }

    return ['corpo' => $corpo, 'variaveis' => $variaveis, 'suportado' => $motivo === null, 'motivo' => $motivo, 'botoes' => $botoes];
}

/** Busca os modelos na Meta e atualiza a tabela crm_templates. */
function crmSincronizarTemplates(PDO $pdo): array
{
    $config = crmConfig();
    if (!crmWhatsappConfigurado() || $config['wa_waba_id'] === '') {
        return ['ok' => false, 'erro' => 'Preencha WA_WABA_ID e WA_ACCESS_TOKEN no config.php.'];
    }

    $resultado = metaWaListarTemplates();
    if (isset($resultado['erro'])) {
        return ['ok' => false, 'erro' => $resultado['erro']];
    }

    $agora = crmAgora();
    // O mapa de variáveis (o que vai em {{1}}, {{2}}...) é do CRM: a sincronização não mexe nele. Um modelo de
    // exemplo com o mesmo nome e idioma de um modelo real vira o real e mantém o mapa.
    $salvar = $pdo->prepare(
        'INSERT INTO crm_templates (nome, idioma, categoria, status, corpo, variaveis, botoes, mapa_variaveis, suportado, motivo, exemplo, sincronizado_em)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)
         ON DUPLICATE KEY UPDATE categoria = VALUES(categoria), status = VALUES(status), corpo = VALUES(corpo),
            variaveis = VALUES(variaveis), botoes = VALUES(botoes), suportado = VALUES(suportado), motivo = VALUES(motivo),
            exemplo = 0, sincronizado_em = VALUES(sincronizado_em)'
    );

    foreach ($resultado['modelos'] as $modelo) {
        $analise = crmAnalisarTemplate(is_array($modelo['components'] ?? null) ? $modelo['components'] : []);
        $salvar->execute([
            mb_substr((string) ($modelo['name'] ?? ''), 0, 120),
            mb_substr((string) ($modelo['language'] ?? ''), 0, 15),
            mb_substr(strtoupper((string) ($modelo['category'] ?? '')), 0, 30),
            mb_substr(strtoupper((string) ($modelo['status'] ?? '')), 0, 30),
            $analise['corpo'],
            $analise['variaveis'],
            $analise['botoes'] !== [] ? json_encode($analise['botoes'], JSON_UNESCAPED_UNICODE) : null,
            json_encode(crmMapaPadrao($analise['variaveis']), JSON_UNESCAPED_UNICODE),
            $analise['suportado'] ? 1 : 0,
            $analise['motivo'],
            $agora,
        ]);
    }

    // Modelo que sumiu da Meta (apagado) e os de exemplo do modo de teste saem da lista.
    $pdo->prepare('DELETE FROM crm_templates WHERE sincronizado_em < ? OR exemplo = 1')->execute([$agora]);

    return ['ok' => true, 'total' => count($resultado['modelos'])];
}

// ── Webhook: o que a Meta manda ─────────────────────────────────────────────────

/** Confere o X-Hub-Signature-256 (HMAC-SHA256 do corpo bruto com o app secret), em tempo constante. */
function crmAssinaturaValida(string $corpoBruto, ?string $cabecalho): bool
{
    $segredo = crmConfig()['app_secret'];
    if ($segredo === '' || $cabecalho === null || !str_starts_with($cabecalho, 'sha256=')) {
        return false;
    }

    $recebida = substr($cabecalho, 7);
    if (!preg_match('/^[0-9a-fA-F]{64}$/', $recebida)) {
        return false;
    }

    return hash_equals(hash_hmac('sha256', $corpoBruto, $segredo), strtolower($recebida));
}

/**
 * Guarda o evento bruto (o reenvio do mesmo corpo pela Meta não duplica).
 * Devolve o id do evento novo, ou null se já tinha chegado.
 */
function crmGuardarEvento(PDO $pdo, string $corpoBruto, string $objeto): ?int
{
    $stmt = $pdo->prepare('INSERT IGNORE INTO crm_eventos (recebido_em, corpo_hash, objeto, corpo) VALUES (?, ?, ?, ?)');
    $stmt->execute([crmAgora(), hash('sha256', $corpoBruto), mb_substr($objeto, 0, 40), $corpoBruto]);

    return $stmt->rowCount() > 0 ? (int) $pdo->lastInsertId() : null;
}

/** Processa um evento guardado e marca o resultado (erro fica para reprocessar). */
function crmProcessarEventoGuardado(PDO $pdo, int $eventoId): bool
{
    $stmt = $pdo->prepare('SELECT corpo FROM crm_eventos WHERE id = ?');
    $stmt->execute([$eventoId]);
    $corpo = $stmt->fetchColumn();
    if ($corpo === false) {
        return false;
    }

    try {
        $payload = json_decode((string) $corpo, true);
        crmProcessarPayload($pdo, is_array($payload) ? $payload : []);
        $pdo->prepare('UPDATE crm_eventos SET processado_em = ?, erro = NULL, tentativas = tentativas + 1 WHERE id = ?')
            ->execute([crmAgora(), $eventoId]);

        return true;
    } catch (Throwable $e) {
        Logger::error('Falha ao processar evento do webhook da Meta', [
            'action' => 'crm_evento_falhou',
            'evento_id' => $eventoId,
            'exception' => $e,
        ]);
        $pdo->prepare('UPDATE crm_eventos SET erro = ?, tentativas = tentativas + 1 WHERE id = ?')
            ->execute([mb_substr($e->getMessage(), 0, 255), $eventoId]);

        return false;
    }
}

/** Lê o corpo do webhook: WhatsApp (whatsapp_business_account), Messenger (page) ou Instagram (instagram). */
function crmProcessarPayload(PDO $pdo, array $payload): void
{
    $objeto = (string) ($payload['object'] ?? '');

    if ($objeto === 'whatsapp_business_account') {
        crmProcessarWhatsapp($pdo, $payload);
    } elseif ($objeto === 'page' || $objeto === 'instagram') {
        crmProcessarPagina($pdo, $payload, $objeto === 'page' ? 'messenger' : 'instagram');
    }
}

function crmProcessarWhatsapp(PDO $pdo, array $payload): void
{
    $config = crmConfig();

    foreach ($payload['entry'] ?? [] as $entrada) {
        foreach ($entrada['changes'] ?? [] as $mudanca) {
            if (($mudanca['field'] ?? 'messages') !== 'messages' || !is_array($mudanca['value'] ?? null)) {
                continue;
            }
            $valor = $mudanca['value'];
            $numeroId = (string) ($valor['metadata']['phone_number_id'] ?? '');
            // Só o número configurado (outro número da mesma conta é ignorado).
            if ($numeroId === '' || ($config['wa_phone_number_id'] !== '' && $numeroId !== $config['wa_phone_number_id'])) {
                continue;
            }

            $contatos = is_array($valor['contacts'] ?? null) ? $valor['contacts'] : [];
            foreach ($valor['messages'] ?? [] as $mensagem) {
                if (is_array($mensagem)) {
                    crmRegistrarEntradaWhatsapp($pdo, $mensagem, $contatos);
                }
            }

            foreach ($valor['statuses'] ?? [] as $status) {
                if (is_array($status)) {
                    crmAtualizarStatus($pdo, $status);
                }
            }
        }
    }
}

function crmRegistrarEntradaWhatsapp(PDO $pdo, array $mensagem, array $contatos): void
{
    $metaId = (string) ($mensagem['id'] ?? '');
    $de = crmSoDigitos((string) ($mensagem['from'] ?? ''));
    $tipo = (string) ($mensagem['type'] ?? '');

    if ($metaId === '' || $de === '' || $tipo === 'reaction' || crmMensagemJaExiste($pdo, 'whatsapp', $metaId)) {
        return;
    }

    $contato = $contatos[0] ?? [];
    foreach ($contatos as $possivel) {
        if (($possivel['wa_id'] ?? null) === $de) {
            $contato = $possivel;
        }
    }
    $nomePerfil = crmLimparTexto((string) ($contato['profile']['name'] ?? ''), 200);

    $dados = [
        'direcao' => 'entrada',
        'tipo' => 'texto',
        'corpo' => '',
        'meta_id' => $metaId,
        'status' => 'recebida',
        'criado_em' => crmDeTimestamp($mensagem['timestamp'] ?? null),
    ];

    $payload = null; // botão de resposta rápida de um modelo (ex.: "crm:reserva:55:0" no lembrete)
    $tiposMidia = ['image' => 'image', 'sticker' => 'image', 'audio' => 'audio', 'video' => 'video', 'document' => 'document'];
    if ($tipo === 'text') {
        $dados['corpo'] = crmLimparTexto((string) ($mensagem['text']['body'] ?? ''), 4096);
    } elseif ($tipo === 'button') {
        $dados['corpo'] = crmLimparTexto((string) ($mensagem['button']['text'] ?? ''), 4096);
        $payload = mb_substr((string) ($mensagem['button']['payload'] ?? ''), 0, 200);
    } elseif ($tipo === 'interactive') {
        $dados['corpo'] = crmLimparTexto((string) ($mensagem['interactive']['button_reply']['title'] ?? $mensagem['interactive']['list_reply']['title'] ?? ''), 4096);
    } elseif (isset($tiposMidia[$tipo]) && is_array($mensagem[$tipo] ?? null)) {
        $parte = $mensagem[$tipo];
        $dados['tipo'] = 'midia';
        $dados['midia_tipo'] = $tiposMidia[$tipo];
        $dados['midia_id'] = mb_substr((string) ($parte['id'] ?? ''), 0, 200);
        $dados['midia_mime'] = mb_substr((string) ($parte['mime_type'] ?? ''), 0, 120);
        $dados['midia_nome'] = $tipo === 'document' ? crmLimparTexto((string) ($parte['filename'] ?? ''), 200) : null;
        $dados['corpo'] = $tipo === 'audio' ? '' : crmLimparTexto((string) ($parte['caption'] ?? ''), 1024);
    } elseif ($tipo === 'location' && is_array($mensagem['location'] ?? null)) {
        $lat = (float) ($mensagem['location']['latitude'] ?? 0);
        $lng = (float) ($mensagem['location']['longitude'] ?? 0);
        $dados['corpo'] = 'Localização: https://maps.google.com/?q=' . $lat . ',' . $lng;
    }

    if ($dados['tipo'] === 'texto' && $dados['corpo'] === '') {
        $dados['tipo'] = 'nao_suportada';
        $dados['corpo'] = 'Tipo: ' . mb_substr($tipo !== '' ? $tipo : 'desconhecido', 0, 40);
    }

    $conversa = crmObterConversa($pdo, 'whatsapp', $de, $nomePerfil !== '' ? $nomePerfil : null);
    crmInserirMensagem($pdo, $conversa, $dados);

    // Descadastro, botão do lembrete e mensagem de fora do horário (lib/CrmAutomacao.php).
    crmPosEntrada($pdo, (int) $conversa['id'], $dados, $payload);
}

/** Status de entrega do WhatsApp (enviada, entregue, lida, falhou). Nunca volta para trás. */
function crmAtualizarStatus(PDO $pdo, array $status): void
{
    $mapa = ['sent' => 'enviada', 'delivered' => 'entregue', 'read' => 'lida', 'failed' => 'falhou'];
    $ordem = ['enviando' => 0, 'enviada' => 1, 'entregue' => 2, 'lida' => 3, 'falhou' => 4];
    $novo = $mapa[(string) ($status['status'] ?? '')] ?? null;
    $metaId = (string) ($status['id'] ?? '');
    if ($novo === null || $metaId === '') {
        return;
    }

    $stmt = $pdo->prepare('SELECT id, status FROM crm_mensagens WHERE meta_id_hash = ?');
    $stmt->execute([crmHashMetaId('whatsapp', $metaId)]);
    $mensagem = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$mensagem || ($ordem[$mensagem['status']] ?? -1) >= $ordem[$novo]) {
        return;
    }

    $erro = null;
    if ($novo === 'falhou') {
        $codigo = $status['errors'][0]['code'] ?? null;
        $erro = metaErroAmigavel(400, is_numeric($codigo) ? (int) $codigo : null);
    }

    $pdo->prepare('UPDATE crm_mensagens SET status = ?, erro = COALESCE(?, erro), atualizado_em = ? WHERE id = ?')
        ->execute([$novo, $erro, crmAgora(), $mensagem['id']]);
}

function crmProcessarPagina(PDO $pdo, array $payload, string $canal): void
{
    $config = crmConfig();
    $idEsperado = $canal === 'messenger' ? $config['page_id'] : $config['ig_id'];

    foreach ($payload['entry'] ?? [] as $entrada) {
        $idEntrada = (string) ($entrada['id'] ?? '');
        if ($idEntrada === '' || ($idEsperado !== '' && $idEntrada !== $idEsperado)) {
            continue;
        }

        foreach ($entrada['messaging'] ?? [] as $evento) {
            $mensagem = $evento['message'] ?? null;
            if (!is_array($mensagem) || !empty($mensagem['is_deleted'])) {
                continue; // entrega, leitura, reação... ficam de fora por enquanto
            }

            $eco = !empty($mensagem['is_echo']);
            $pessoa = (string) ($eco ? ($evento['recipient']['id'] ?? '') : ($evento['sender']['id'] ?? ''));
            $mid = (string) ($mensagem['mid'] ?? '');
            if (!preg_match('/^\d{5,40}$/', $pessoa) || $mid === '' || crmMensagemJaExiste($pdo, $canal, $mid)) {
                continue; // eco do que o próprio CRM mandou já está gravado com este mid
            }

            $quando = isset($evento['timestamp']) && is_numeric($evento['timestamp'])
                ? crmDeTimestamp((int) floor(((int) $evento['timestamp']) / 1000))
                : crmAgora();

            $dados = [
                'direcao' => $eco ? 'saida' : 'entrada',
                'tipo' => 'texto',
                'corpo' => crmLimparTexto((string) ($mensagem['text'] ?? ''), 4096),
                'meta_id' => mb_substr($mid, 0, 500),
                'status' => $eco ? 'enviada' : 'recebida',
                'fora_do_sistema' => $eco,
                'criado_em' => $quando,
            ];

            $anexo = $mensagem['attachments'][0] ?? null;
            if ($dados['corpo'] === '' && is_array($anexo)) {
                $tipoAnexo = (string) ($anexo['type'] ?? '');
                $url = (string) ($anexo['payload']['url'] ?? '');
                $tipos = ['image' => 'image', 'video' => 'video', 'audio' => 'audio', 'file' => 'document'];
                if (isset($tipos[$tipoAnexo]) && $url !== '' && metaHostMidiaPermitido($url)) {
                    $dados['tipo'] = 'midia';
                    $dados['midia_tipo'] = $tipos[$tipoAnexo];
                    $dados['midia_url'] = $url;
                } else {
                    $dados['tipo'] = 'nao_suportada';
                    $dados['corpo'] = 'Tipo: ' . mb_substr($tipoAnexo !== '' ? $tipoAnexo : 'desconhecido', 0, 40);
                }
            } elseif ($dados['corpo'] === '') {
                $dados['tipo'] = 'nao_suportada';
                $dados['corpo'] = 'Tipo: desconhecido';
            }

            $nova = !crmConversaExiste($pdo, $canal, $pessoa);
            $conversa = crmObterConversa($pdo, $canal, $pessoa);
            crmInserirMensagem($pdo, $conversa, $dados);

            if ($nova) {
                crmCompletarPerfilSocial($pdo, $conversa);
            }
            if (!$eco) {
                crmPosEntrada($pdo, (int) $conversa['id'], $dados, null);
            }
        }
    }
}

function crmConversaExiste(PDO $pdo, string $canal, string $externo): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM crm_conversas WHERE canal = ? AND contato_externo = ?');
    $stmt->execute([$canal, $externo]);

    return (bool) $stmt->fetchColumn();
}

/** A Meta não manda o nome no Messenger/Instagram: busca no perfil (se falhar, fica sem nome). */
function crmCompletarPerfilSocial(PDO $pdo, array $conversa): void
{
    $perfil = metaPerfilSocial($conversa['contato_externo'], $conversa['canal']);
    if ($perfil['nome'] === null && $perfil['usuario'] === null) {
        return;
    }

    $pdo->prepare("UPDATE crm_conversas SET nome_contato = IF(nome_contato = '', ?, nome_contato), usuario_social = ? WHERE id = ?")
        ->execute([mb_substr((string) ($perfil['nome'] ?? ''), 0, 200), $perfil['usuario'], $conversa['id']]);
}

/** "SAIR"/"PARAR": encerra, bloqueia novos envios e confirma por escrito (a janela está aberta). */
function crmDescadastrar(PDO $pdo, int $conversaId): void
{
    $pdo->prepare("UPDATE crm_conversas SET descadastrado = 1, descadastrado_em = ?, estado = 'encerrada' WHERE id = ?")
        ->execute([crmAgora(), $conversaId]);

    $conversa = crmBuscarConversa($pdo, $conversaId);
    crmMensagemSistema($pdo, $conversa, 'O contato pediu para não receber mais mensagens. Os envios foram bloqueados.');
    crmEnviarTexto($pdo, $conversa, CRM_CONFIRMACAO_DESCADASTRO, ['id' => null, 'nome' => CRM_AUTOR_AUTOMATICO], [
        'mesmo_descadastrado' => true,
        'automatica' => true,
    ]);
    if ($conversa['canal'] === 'whatsapp') {
        // Lembretes e campanhas que ainda estavam na fila para este telefone não saem mais.
        crmCancelarEnviosDoTelefone($pdo, (string) $conversa['contato_externo'], 'O contato pediu para não receber mensagens.');
    }
    Logger::audit('crm_contato_descadastrado', ['conversa_id' => $conversaId, 'canal' => $conversa['canal']]);
}

/** Apaga eventos brutos já processados com mais de 30 dias (a conversa continua gravada). */
function crmLimparEventosAntigos(PDO $pdo): void
{
    $limite = (new DateTime('now', new DateTimeZone(CRM_FUSO)))->modify('-30 days')->format('Y-m-d H:i:s');
    $pdo->prepare('DELETE FROM crm_eventos WHERE processado_em IS NOT NULL AND recebido_em < ? LIMIT 500')->execute([$limite]);
}

// ── Custo do mês (modelos do WhatsApp) ──────────────────────────────────────────

/** Modelos cobráveis enviados no mês (Y-m) por categoria, com o custo estimado em reais. */
function crmCustoMes(PDO $pdo, string $mes): array
{
    $config = crmConfig();
    $inicio = $mes . '-01 00:00:00';
    $fim = (new DateTime($inicio))->modify('+1 month')->format('Y-m-d H:i:s');

    $stmt = $pdo->prepare(
        "SELECT template_categoria AS categoria, SUM(cobravel = 1) AS cobradas, SUM(cobravel = 0) AS gratis
         FROM crm_mensagens
         WHERE tipo = 'template' AND status NOT IN ('falhou', 'simulada') AND criado_em >= ? AND criado_em < ?
         GROUP BY template_categoria"
    );
    $stmt->execute([$inicio, $fim]);

    $linhas = [];
    $total = 0.0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
        $categoria = (string) $linha['categoria'];
        $precoReal = ($config['preco_usd'][$categoria] ?? 0) * $config['dolar'];
        $custo = (int) $linha['cobradas'] * $precoReal;
        $total += $custo;
        $linhas[] = [
            'categoria' => CRM_CATEGORIAS_TEMPLATE[$categoria] ?? $categoria,
            'cobradas' => (int) $linha['cobradas'],
            'gratis' => (int) $linha['gratis'],
            'preco' => $precoReal,
            'custo' => $custo,
        ];
    }

    $respostas = $pdo->prepare(
        "SELECT COUNT(*) FROM crm_mensagens m JOIN crm_conversas c ON c.id = m.conversa_id
         WHERE m.direcao = 'saida' AND m.tipo = 'texto' AND c.canal = 'whatsapp' AND m.status NOT IN ('falhou', 'simulada')
           AND m.fora_do_sistema = 0 AND m.criado_em >= ? AND m.criado_em < ?"
    );
    $respostas->execute([$inicio, $fim]);

    return [
        'linhas' => $linhas,
        'respostas_gratis' => (int) $respostas->fetchColumn(),
        'total' => $total,
        'total_com_iof' => $total * (1 + $config['iof']),
    ];
}
