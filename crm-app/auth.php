<?php
// Controle de sessão e permissões do APP DO CRM (cópia adaptada do auth.php do site).
// Mesmos usuários e senhas (tabela funcionarios do mesmo banco), mas login e sessão próprios:
// entrar no site não entra no CRM e vice-versa. Ao mudar regra de login/senha no site, traga para cá
// (diferenças: nome da sessão, crmPodeUsar(), páginas de login/saída e linkCrmContato()).
// Inclua este arquivo antes de qualquer saída HTML nas páginas protegidas.

require_once __DIR__ . '/lib/Logger.php';
require_once __DIR__ . '/lib/Historico.php';
Logger::init();

if (session_status() === PHP_SESSION_NONE) {
    // Nome próprio: mesmo que o app rode no mesmo domínio do site (ex.: /crm/), as sessões não se misturam.
    session_name('crm_app_sessao');
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'cookie_secure' => !empty($_SERVER['HTTPS']),
    ]);
}

const NIVEL_ATENDENTE = 1;
const NIVEL_GERENTE = 2;
const NIVEL_SUPERIOR = 3;
const NIVEL_DESENVOLVEDOR = 4;

// Nível reservado exclusivamente para uso interno de desenvolvimento/depuração.
// Não é atribuível pela interface de funcionarios.php — só existe via acesso
// direto ao banco — e mesmo assim só concede acesso de fato a este usuário.
const USUARIO_DESENVOLVEDOR = 'matheus.dias';

const CHURRASCARIA_PADRAO = 'Churrascaria Pampulha';
const CHURRASCARIAS_RESERVA = [
    CHURRASCARIA_PADRAO,
    'Casarão Itau',
];

const LOGIN_MAX_TENTATIVAS = 5;
const LOGIN_JANELA_SEGUNDOS = 900;   // 15 minutos para acumular tentativas
const LOGIN_BLOQUEIO_SEGUNDOS = 900; // 15 minutos de bloqueio ao atingir o limite
const SESSAO_INATIVIDADE_SEGUNDOS = 3600; // 1 hora sem atividade real do usuario
const SESSAO_PING_ATIVIDADE_SEGUNDOS = 60;

function clienteIp(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

/**
 * Retorna quantos segundos faltam de bloqueio para o IP informado (0 = liberado).
 */
function verificarBloqueioLogin(PDO $pdo, string $ip): int
{
    $stmt = $pdo->prepare('SELECT bloqueado_until FROM login_attempts WHERE ip = ?');
    $stmt->execute([$ip]);
    $tentativa = $stmt->fetch();

    if (!$tentativa || $tentativa['bloqueado_until'] === null) {
        return 0;
    }

    $restante = strtotime($tentativa['bloqueado_until']) - time();

    return $restante > 0 ? $restante : 0;
}

function registrarTentativaFalhaLogin(PDO $pdo, string $ip): void
{
    $stmt = $pdo->prepare('SELECT tentativas, primeira_tentativa FROM login_attempts WHERE ip = ?');
    $stmt->execute([$ip]);
    $tentativa = $stmt->fetch();

    if (!$tentativa || strtotime($tentativa['primeira_tentativa']) < time() - LOGIN_JANELA_SEGUNDOS) {
        $pdo->prepare('
            INSERT INTO login_attempts (ip, tentativas, primeira_tentativa, ultima_tentativa, bloqueado_until)
            VALUES (?, 1, NOW(), NOW(), NULL)
            ON DUPLICATE KEY UPDATE tentativas = 1, primeira_tentativa = NOW(), ultima_tentativa = NOW(), bloqueado_until = NULL
        ')->execute([$ip]);

        return;
    }

    $novasTentativas = (int) $tentativa['tentativas'] + 1;
    $bloqueadoUntil = $novasTentativas >= LOGIN_MAX_TENTATIVAS
        ? date('Y-m-d H:i:s', time() + LOGIN_BLOQUEIO_SEGUNDOS)
        : null;

    if ($bloqueadoUntil !== null) {
        Logger::warn('IP bloqueado por excesso de tentativas de login', [
            'action' => 'login_ip_blocked',
            'ip' => $ip,
            'tentativas' => $novasTentativas,
            'bloqueado_until' => $bloqueadoUntil,
        ]);
    }

    $pdo->prepare('UPDATE login_attempts SET tentativas = ?, ultima_tentativa = NOW(), bloqueado_until = ? WHERE ip = ?')
        ->execute([$novasTentativas, $bloqueadoUntil, $ip]);
}

function limparTentativasLogin(PDO $pdo, string $ip): void
{
    $pdo->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([$ip]);
}

function encerrarSessao(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }

    session_destroy();
}

function sessaoExpiradaPorInatividade(): bool
{
    $ultimaAtividade = (int) ($_SESSION['ultima_atividade_usuario'] ?? 0);

    return $ultimaAtividade > 0 && time() - $ultimaAtividade > SESSAO_INATIVIDADE_SEGUNDOS;
}

function registrarAtividadeUsuario(): void
{
    if (!empty($_SESSION['funcionario_id'])) {
        $_SESSION['ultima_atividade_usuario'] = time();
    }
}

function requisicaoAtualizacaoAutomaticaDashboard(): bool
{
    return ($_SERVER['HTTP_X_DASHBOARD_AUTO_REFRESH'] ?? '') === '1';
}

function funcionarioLogado(): bool
{
    if (empty($_SESSION['funcionario_id'])) {
        return false;
    }

    if (sessaoExpiradaPorInatividade()) {
        Logger::audit('session_expired_by_inactivity', ['user_id' => $_SESSION['funcionario_id']]);
        encerrarSessao();

        return false;
    }

    return true;
}

function nivelFuncionario(): int
{
    return (int) ($_SESSION['funcionario_nivel'] ?? 0);
}

function exigirLogin(): void
{
    if (!funcionarioLogado()) {
        // Volta para a tela pedida depois de entrar (ex.: o ícone do WhatsApp no site abre crm.php?abrir_cliente=10).
        $pedidaCrm = basename((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH)) . (($q = (string) ($_SERVER['QUERY_STRING'] ?? '')) !== '' ? '?' . $q : '');
        $parametrosLogin = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && crmDestinoSeguro($pedidaCrm) !== null ? ['voltar' => $pedidaCrm] : [];
        header('Location: index.php' . ($parametrosLogin ? '?' . http_build_query($parametrosLogin) : ''));
        exit;
    }

    if (!requisicaoAtualizacaoAutomaticaDashboard()) {
        registrarAtividadeUsuario();
    }
}

function exigirNivel(int $nivelMinimo): void
{
    exigirLogin();

    if (nivelFuncionario() < $nivelMinimo) {
        Logger::warn('Acesso negado por nivel insuficiente', [
            'action' => 'access_denied',
            'nivel_atual' => nivelFuncionario(),
            'nivel_exigido' => $nivelMinimo,
            'uri' => $_SERVER['REQUEST_URI'] ?? null,
        ]);
        http_response_code(403);
        die('Acesso negado: seu nível de permissão não tem acesso a esta página.');
    }
}

function csrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function verificarCsrf(): void
{
    $tokenEnviado = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['csrf_token'] ?? '', $tokenEnviado)) {
        Logger::warn('Token CSRF invalido ou ausente', [
            'action' => 'csrf_invalid',
            'uri' => $_SERVER['REQUEST_URI'] ?? null,
        ]);
        http_response_code(403);
        die('Token de segurança inválido. Volte e atualize a página.');
    }
}

function renderizarControleSessao(): void
{
    $config = [
        'timeoutMs' => SESSAO_INATIVIDADE_SEGUNDOS * 1000,
        'pingIntervalMs' => SESSAO_PING_ATIVIDADE_SEGUNDOS * 1000,
        'lastActivityMs' => ((int) ($_SESSION['ultima_atividade_usuario'] ?? time())) * 1000,
        'pingUrl' => 'atividade.php',
        'logoutUrl' => 'logout.php?timeout=1',
        'storageKey' => 'crm-app:lastUserActivity:' . (int) ($_SESSION['funcionario_id'] ?? 0),
    ];

    echo '<script>window.AppSessaoConfig = ' . json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ';</script>' . PHP_EOL;
    echo '<script src="logger.js?v=20261201-1"></script>' . PHP_EOL;
    echo '<script src="sessao.js?v=20261201-1"></script>' . PHP_EOL;
}

function churrascariaReservaValida(?string $churrascaria): bool
{
    return in_array($churrascaria ?? '', CHURRASCARIAS_RESERVA, true);
}

function garantirColunaChurrascaria(PDO $pdo): void
{
    static $verificado = false;

    if ($verificado) {
        return;
    }

    $stmt = $pdo->query("SHOW COLUMNS FROM reservas LIKE 'churrascaria'");
    if (!$stmt->fetch()) {
        $pdo->exec(
            "ALTER TABLE reservas
             ADD COLUMN churrascaria VARCHAR(60) NOT NULL DEFAULT 'Churrascaria Pampulha' AFTER telefone"
        );
    }

    $verificado = true;
}

function garantirColunaChurrascariaMesas(PDO $pdo): void
{
    static $verificado = false;

    if ($verificado) {
        return;
    }

    $stmt = $pdo->query("SHOW COLUMNS FROM mesas LIKE 'churrascaria'");
    if (!$stmt->fetch()) {
        $pdo->exec(
            "ALTER TABLE mesas
             ADD COLUMN churrascaria VARCHAR(60) NOT NULL DEFAULT 'Churrascaria Pampulha' AFTER capacidade"
        );
    }

    $verificado = true;
}

function garantirTabelaTiposReserva(PDO $pdo): void
{
    static $verificado = false;

    if ($verificado) {
        return;
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS tipos_reserva (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            nome VARCHAR(60) NOT NULL,
            criado_por INT UNSIGNED NULL,
            criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_tipos_reserva_nome (nome),
            CONSTRAINT fk_tipos_reserva_funcionario FOREIGN KEY (criado_por) REFERENCES funcionarios(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    $stmt = $pdo->query('SELECT COUNT(*) AS total FROM tipos_reserva');
    if ((int) $stmt->fetch()['total'] === 0) {
        $padrao = ['Aniversário', 'Casamento', 'Confraternização', 'Reunião de negócios', 'Outro'];
        $insercao = $pdo->prepare('INSERT INTO tipos_reserva (nome) VALUES (?)');
        foreach ($padrao as $nomeTipo) {
            $insercao->execute([$nomeTipo]);
        }
    }

    $verificado = true;
}

function garantirColunaTipoReserva(PDO $pdo): void
{
    static $verificado = false;

    if ($verificado) {
        return;
    }

    $stmt = $pdo->query("SHOW COLUMNS FROM reservas LIKE 'tipo_reserva'");
    if (!$stmt->fetch()) {
        $pdo->exec('ALTER TABLE reservas ADD COLUMN tipo_reserva VARCHAR(60) NULL AFTER churrascaria');
    }

    $verificado = true;
}

function garantirTabelaClientes(PDO $pdo): void
{
    static $verificado = false;

    if ($verificado) {
        return;
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS clientes (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            nome VARCHAR(100) NOT NULL,
            telefone VARCHAR(20) NOT NULL,
            data_nascimento DATE NULL,
            criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_clientes_telefone (telefone)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    $verificado = true;
}

function garantirColunaChurrascariaClientes(PDO $pdo): void
{
    static $verificado = false;

    if ($verificado) {
        return;
    }

    $stmt = $pdo->query("SHOW COLUMNS FROM clientes LIKE 'churrascaria'");
    if (!$stmt->fetch()) {
        $pdo->exec(
            "ALTER TABLE clientes
             ADD COLUMN churrascaria VARCHAR(60) NOT NULL DEFAULT 'Churrascaria Pampulha' AFTER telefone"
        );
    }

    $verificado = true;
}

function salvarClienteAutomatico(PDO $pdo, string $nome, string $telefone, ?string $dataNascimento = null, ?string $churrascaria = null): void
{
    if ($nome === '' || $telefone === '') {
        return;
    }

    garantirTabelaClientes($pdo);
    garantirColunaChurrascariaClientes($pdo);

    $churrascaria = $churrascaria !== null && $churrascaria !== '' ? $churrascaria : CHURRASCARIA_PADRAO;

    $buscaCliente = $pdo->prepare('SELECT * FROM clientes WHERE telefone = ?');
    $buscaCliente->execute([$telefone]);
    $clienteAntes = $buscaCliente->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($dataNascimento !== null) {
        $pdo->prepare(
            'INSERT INTO clientes (nome, telefone, churrascaria, data_nascimento) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE nome = VALUES(nome), churrascaria = VALUES(churrascaria), data_nascimento = VALUES(data_nascimento)'
        )->execute([$nome, $telefone, $churrascaria, $dataNascimento]);
    } else {
        $pdo->prepare(
            'INSERT INTO clientes (nome, telefone, churrascaria) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE nome = VALUES(nome), churrascaria = VALUES(churrascaria)'
        )->execute([$nome, $telefone, $churrascaria]);
    }

    // Cliente criado ou atualizado sozinho a partir de uma reserva também entra no histórico.
    $buscaCliente->execute([$telefone]);
    $clienteDepois = $buscaCliente->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($clienteDepois !== null) {
        registrarHistorico(
            $pdo,
            'cliente',
            (int) $clienteDepois['id'],
            $clienteAntes === null ? 'criou' : 'editou',
            historicoDescrever('cliente', $clienteDepois) . ' (pela reserva)',
            $clienteAntes,
            $clienteDepois
        );
    }
}

function garantirColunaMesasAlocadasReservas(PDO $pdo): void
{
    static $verificado = false;

    if ($verificado) {
        return;
    }

    $stmt = $pdo->query("SHOW COLUMNS FROM reservas LIKE 'mesas_alocadas'");
    if (!$stmt->fetch()) {
        $pdo->exec('ALTER TABLE reservas ADD COLUMN mesas_alocadas VARCHAR(120) NULL AFTER pessoas');
    }

    $verificado = true;
}

/**
 * Calcula quais mesas usar para uma reserva: prioriza mesa de 2 lugares para 2 pessoas,
 * mesa de 4 lugares para 3 ou 4 pessoas, e combina mesas maiores->menores para grupos maiores.
 */
function calcularMesasReserva(PDO $pdo, string $churrascaria, int $pessoas): string
{
    if ($pessoas < 1) {
        return '';
    }

    $stmt = $pdo->prepare('SELECT capacidade, quantidade FROM mesas WHERE churrascaria = ? ORDER BY capacidade ASC');
    $stmt->execute([$churrascaria]);
    $disponiveis = [];
    foreach ($stmt->fetchAll() as $mesa) {
        $disponiveis[(int) $mesa['capacidade']] = (int) $mesa['quantidade'];
    }

    if (empty($disponiveis)) {
        return 'Nenhuma mesa cadastrada';
    }

    $usadas = [];

    if ($pessoas <= 2 && !empty($disponiveis[2])) {
        $disponiveis[2]--;
        $usadas[2] = ($usadas[2] ?? 0) + 1;
    } elseif ($pessoas <= 4 && !empty($disponiveis[4])) {
        $disponiveis[4]--;
        $usadas[4] = ($usadas[4] ?? 0) + 1;
    } else {
        $restante = $pessoas;
        $capacidadesDesc = array_keys($disponiveis);
        rsort($capacidadesDesc);

        while ($restante > 0) {
            $alocou = false;

            foreach ($capacidadesDesc as $capacidade) {
                if ($disponiveis[$capacidade] > 0) {
                    $disponiveis[$capacidade]--;
                    $usadas[$capacidade] = ($usadas[$capacidade] ?? 0) + 1;
                    $restante -= $capacidade;
                    $alocou = true;
                    break;
                }
            }

            if (!$alocou) {
                $usadas['extra'] = ($usadas['extra'] ?? 0) + 1;
                $restante -= max($capacidadesDesc ?: [1]);
            }
        }
    }

    if (empty($usadas)) {
        $maiorCapacidade = max(array_keys($disponiveis));
        $usadas[$maiorCapacidade] = 1;
    }

    $descricoes = [];
    foreach ($usadas as $capacidade => $quantidade) {
        if ($capacidade === 'extra') {
            $descricoes[] = $quantidade . ' mesa(s) extra';
            continue;
        }
        $descricoes[] = $quantidade . ' mesa(s) de ' . $capacidade;
    }

    return implode(' + ', $descricoes);
}

/**
 * Churrascarias que o funcionário pode escolher no menu (chave usada em ?churrascaria=).
 * "Todos" só aparece para nível superior, como já era no dashboard.
 */
function opcoesChurrascariaNavegacao(): array
{
    $opcoes = [
        'pampulha' => CHURRASCARIA_PADRAO,
        'casarao-itau' => 'Casarão Itau',
    ];

    if (nivelFuncionario() >= NIVEL_SUPERIOR) {
        $opcoes['todas'] = 'Todos';
    }

    return $opcoes;
}

/**
 * Churrascaria escolhida pelo funcionário, guardada na sessão para valer em todas as telas.
 * Um ?churrascaria= válido no endereço troca a escolha; a atualização automática do
 * dashboard não grava, para uma aba antiga não desfazer a troca feita em outra aba.
 */
function churrascariaSelecionada(): string
{
    static $atual = null;

    if ($atual !== null) {
        return $atual;
    }

    $opcoes = opcoesChurrascariaNavegacao();
    $pedida = $_GET['churrascaria'] ?? null;

    if (is_string($pedida) && array_key_exists($pedida, $opcoes)) {
        if (!requisicaoAtualizacaoAutomaticaDashboard()) {
            $_SESSION['churrascaria_selecionada'] = $pedida;
        }

        return $atual = $pedida;
    }

    $salva = $_SESSION['churrascaria_selecionada'] ?? 'pampulha';

    return $atual = array_key_exists($salva, $opcoes) ? $salva : 'pampulha';
}

/** Nome gravado no banco da churrascaria escolhida, ou null quando é "Todos". */
function nomeChurrascariaSelecionada(): ?string
{
    $chave = churrascariaSelecionada();

    return $chave === 'todas' ? null : opcoesChurrascariaNavegacao()[$chave];
}

function temaCasaraoAtivo(): bool
{
    return churrascariaSelecionada() === 'casarao-itau';
}

/** Endereço da página atual com outra churrascaria, mantendo os demais filtros do endereço. */
function urlTrocarChurrascaria(string $chave): string
{
    $parametros = $_GET;
    $parametros['churrascaria'] = $chave;
    unset($parametros['pagina']);

    return basename($_SERVER['SCRIPT_NAME'] ?? 'crm.php') . '?' . http_build_query($parametros);
}

function logoChurrascaria(?string $churrascaria): string
{
    return $churrascaria === 'Casarão Itau' ? 'logo-casarao-itau.png' : 'logo-pampulha.png';
}

function e(?string $valor): string
{
    return htmlspecialchars($valor ?? '', ENT_QUOTES, 'UTF-8');
}

function nomeNivel(int $nivel): string
{
    switch ($nivel) {
        case NIVEL_DESENVOLVEDOR:
            return 'Desenvolvedor';
        case NIVEL_SUPERIOR:
            return 'Nível Superior';
        case NIVEL_GERENTE:
            return 'Gerente';
        case NIVEL_ATENDENTE:
            return 'Atendente';
        default:
            return 'Desconhecido';
    }
}

/**
 * Acesso de desenvolvedor exige nível 4 E ser exatamente o usuário
 * USUARIO_DESENVOLVEDOR — dupla checagem para que elevar alguém a nível 4
 * por engano (ou um bug na UI) nunca seja suficiente, por si só, para
 * liberar a área de depuração.
 */
function ehDesenvolvedorAutorizado(): bool
{
    return nivelFuncionario() >= NIVEL_DESENVOLVEDOR
        && strcasecmp((string) ($_SESSION['funcionario_usuario'] ?? ''), USUARIO_DESENVOLVEDOR) === 0;
}

/**
 * Ícone do WhatsApp que abre no CRM a conversa do telefone deste cliente ou reserva (ou a "Nova conversa"
 * já preenchida). $tipo: 'cliente' ou 'reserva'. O endereço leva só o id, nunca o telefone (o endereço
 * entra nos logs). Enquanto o CRM for só do desenvolvedor, os outros funcionários não veem nada.
 * Usa title/aria-label (sem texto), para não mudar o texto da célula que as buscas da tela leem.
 */
function linkCrmContato(string $tipo, $id, ?string $telefone): string
{
    $digitos = preg_replace('/\D+/', '', (string) $telefone) ?? '';
    if ((int) $id < 1 || strlen($digitos) < 10 || !ehDesenvolvedorAutorizado()) {
        return '';
    }

    $url = 'crm.php?' . http_build_query([$tipo === 'reserva' ? 'abrir_reserva' : 'abrir_cliente' => (int) $id]);

    return '<a href="' . e($url) . '" class="link-crm" title="Conversar pelo CRM (WhatsApp)" aria-label="Conversar pelo CRM (WhatsApp)"><i class="fa-brands fa-whatsapp" aria-hidden="true"></i></a>';
}

function exigirDesenvolvedor(): void
{
    exigirLogin();

    if (!ehDesenvolvedorAutorizado()) {
        Logger::warn('Acesso negado a area de desenvolvedor', [
            'action' => 'dev_access_denied',
            'nivel_atual' => nivelFuncionario(),
            'usuario' => $_SESSION['funcionario_usuario'] ?? null,
        ]);
        http_response_code(403);
        die('Acesso negado: esta área é restrita ao desenvolvedor responsável pelo sistema.');
    }
}

/**
 * Quem pode entrar no app do CRM. Nesta fase, como já era no site, só o desenvolvedor.
 * Para liberar a equipe, troque por um nível (ex.: nivelFuncionario() >= NIVEL_ATENDENTE) e revise as telas.
 */
function crmPodeUsar(): bool
{
    return ehDesenvolvedorAutorizado();
}

/** Tela do próprio app para onde voltar depois do login (só arquivo .php desta pasta, nunca outro site). */
function crmDestinoSeguro(?string $destino): ?string
{
    $destino = (string) $destino;
    if (!preg_match('/^(crm[a-z-]*|clientes-duplicados)\.php(\?[^#\s]*)?$/', $destino)) {
        return null;
    }

    return strlen($destino) <= 500 ? $destino : null;
}
