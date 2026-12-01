<?php
// Avisos do CRM com a aba fechada (Web Push, o padrão dos navegadores; sem serviço pago nem biblioteca).
// - Cada navegador/celular que liga o sino do CRM fica em crm_push (endpoint do serviço de push do navegador
//   e as duas chaves dele). Só serviços de push conhecidos são aceitos (o servidor faz POST nesse endereço).
// - O par de chaves VAPID do site (P-256) é criado sozinho na primeira vez e fica em crm_ajustes.
// - O conteúdo vai cifrado (RFC 8291, aes128gcm): o serviço de push do Google/Apple/Mozilla não lê o texto.
// - Quem recebe: o responsável pela conversa; sem responsável, todos que ligaram o aviso.
// - Nada aqui depende de sessão (o webhook chama crmPushMensagemNova).

const CRM_PUSH_HOSTS = [
    'fcm.googleapis.com',            // Chrome, Edge (Android e computador), Samsung Internet
    'updates.push.services.mozilla.com',
    'web.push.apple.com',             // Safari e app instalado no iPhone (iOS 16.4+)
    'notify.windows.com',             // Edge antigo no Windows (*.notify.windows.com)
];
const CRM_PUSH_FALHAS_MAXIMAS = 5;    // inscrição que falha 5 vezes seguidas é apagada
const CRM_PUSH_ATRASO_MAXIMO = 21600; // mensagem que chegou com mais de 6 h de atraso não avisa

function crmB64url(string $binario): string
{
    return rtrim(strtr(base64_encode($binario), '+/', '-_'), '=');
}

function crmB64urlDecodificar(string $texto): string
{
    $texto = strtr(trim($texto), '-_', '+/');
    $decodificado = base64_decode($texto . str_repeat('=', (4 - strlen($texto) % 4) % 4), true);

    return $decodificado === false ? '' : $decodificado;
}

/** Endereço de push aceito: https de um serviço de push conhecido. */
function crmPushEndpointValido(string $endpoint): bool
{
    if (strlen($endpoint) > 1000 || !preg_match('#^https://([a-z0-9.-]+)(:443)?/#i', $endpoint, $m)) {
        return false;
    }
    $host = strtolower($m[1]);
    foreach (CRM_PUSH_HOSTS as $permitido) {
        if ($host === $permitido || str_ends_with($host, '.' . $permitido)) {
            return true;
        }
    }

    return false;
}

/** Opções do openssl para criar chave EC. No PHP do Windows (XAMPP) o openssl.cnf não vem no caminho padrão. */
function crmPushOpcoesOpenssl(): array
{
    $opcoes = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
    if (PHP_OS_FAMILY === 'Windows' && getenv('OPENSSL_CONF') === false) {
        foreach ([dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', dirname(PHP_BINARY, 2) . '/apache/conf/openssl.cnf'] as $cnf) {
            if (is_file($cnf)) {
                $opcoes['config'] = $cnf;
                break;
            }
        }
    }

    return $opcoes;
}

/** Nova chave P-256 (OpenSSLAsymmetricKey) ou null. */
function crmPushNovaChave()
{
    $chave = @openssl_pkey_new(crmPushOpcoesOpenssl());

    return $chave === false ? null : $chave;
}

/** Ponto público não comprimido (65 bytes: 0x04 || X || Y). */
function crmPushPontoPublico($chave): ?string
{
    $detalhes = openssl_pkey_get_details($chave);
    if (!is_array($detalhes) || empty($detalhes['ec']['x']) || empty($detalhes['ec']['y'])) {
        return null;
    }

    return "\x04" . str_pad($detalhes['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($detalhes['ec']['y'], 32, "\0", STR_PAD_LEFT);
}

/** PEM de uma chave pública P-256 a partir do ponto de 65 bytes (o p256dh do navegador). */
function crmPushPemPublica(string $ponto): string
{
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $ponto;

    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/** Chaves VAPID do site: ['privada' => PEM, 'publica' => base64url do ponto]. Cria na primeira vez. */
function crmPushVapid(PDO $pdo): ?array
{
    $ler = function () use ($pdo): ?array {
        $linhas = $pdo->query("SELECT chave, valor FROM crm_ajustes WHERE chave IN ('push_vapid_privada', 'push_vapid_publica')")->fetchAll(PDO::FETCH_KEY_PAIR);

        return !empty($linhas['push_vapid_privada']) && !empty($linhas['push_vapid_publica'])
            ? ['privada' => (string) $linhas['push_vapid_privada'], 'publica' => (string) $linhas['push_vapid_publica']]
            : null;
    };

    $vapid = $ler();
    if ($vapid !== null) {
        return $vapid;
    }

    $chave = crmPushNovaChave();
    $ponto = $chave !== null ? crmPushPontoPublico($chave) : null;
    $pem = '';
    if ($ponto === null || !openssl_pkey_export($chave, $pem, null, crmPushOpcoesOpenssl())) {
        Logger::error('CRM push: o servidor não conseguiu criar as chaves (openssl)', ['action' => 'crm_push_chaves_falhou']);

        return null;
    }

    // INSERT IGNORE: se duas requisições criarem ao mesmo tempo, vale a primeira.
    $agora = crmAgora();
    $gravar = $pdo->prepare('INSERT IGNORE INTO crm_ajustes (chave, valor, atualizado_em) VALUES (?, ?, ?)');
    $gravar->execute(['push_vapid_privada', $pem, $agora]);
    $gravar->execute(['push_vapid_publica', crmB64url($ponto), $agora]);

    return $ler();
}

/** Assinatura ECDSA em DER (SEQUENCE de dois INTEGER) para o formato do JWT (R || S, 64 bytes). */
function crmPushDerParaBruto(string $der): ?string
{
    if (strlen($der) < 8 || ord($der[0]) !== 0x30) {
        return null;
    }
    $pos = (ord($der[1]) & 0x80) ? 2 + (ord($der[1]) & 0x7f) : 2;
    $partes = '';
    for ($i = 0; $i < 2; $i++) {
        if (!isset($der[$pos + 1]) || ord($der[$pos]) !== 0x02) {
            return null;
        }
        $tamanho = ord($der[$pos + 1]);
        $valor = ltrim(substr($der, $pos + 2, $tamanho), "\0");
        if (strlen($valor) > 32) {
            return null;
        }
        $partes .= str_pad($valor, 32, "\0", STR_PAD_LEFT);
        $pos += 2 + $tamanho;
    }

    return $partes;
}

/** Cabeçalho Authorization (VAPID, RFC 8292) para o serviço de push do endpoint. */
function crmPushAutorizacao(array $vapid, string $endpoint, string $assunto): ?string
{
    $partes = parse_url($endpoint);
    $publico = $partes['scheme'] . '://' . $partes['host'] . (isset($partes['port']) ? ':' . $partes['port'] : '');
    $entrada = crmB64url(json_encode(['typ' => 'JWT', 'alg' => 'ES256']))
        . '.' . crmB64url(json_encode(['aud' => $publico, 'exp' => time() + 43200, 'sub' => $assunto], JSON_UNESCAPED_SLASHES));

    $der = '';
    if (!openssl_sign($entrada, $der, $vapid['privada'], OPENSSL_ALGO_SHA256)) {
        return null;
    }
    $bruto = crmPushDerParaBruto($der);

    return $bruto === null ? null : 'vapid t=' . $entrada . '.' . crmB64url($bruto) . ', k=' . $vapid['publica'];
}

/**
 * Cifra o conteúdo para um navegador (RFC 8291 + RFC 8188, aes128gcm, um registro só).
 * $chaveLocal e $sal só são passados nos testes.
 */
function crmPushCifrar(string $conteudo, string $p256dh, string $auth, $chaveLocal = null, ?string $sal = null): ?string
{
    $publicaNavegador = crmB64urlDecodificar($p256dh);
    $segredoAuth = crmB64urlDecodificar($auth);
    if (strlen($publicaNavegador) !== 65 || $publicaNavegador[0] !== "\x04" || strlen($segredoAuth) !== 16) {
        return null;
    }

    $local = $chaveLocal ?? crmPushNovaChave();
    $publicaLocal = $local !== null ? crmPushPontoPublico($local) : null;
    $chaveNavegador = @openssl_pkey_get_public(crmPushPemPublica($publicaNavegador));
    if ($publicaLocal === null || $chaveNavegador === false) {
        return null;
    }
    $compartilhado = openssl_pkey_derive($chaveNavegador, $local, 32);
    if ($compartilhado === false) {
        return null;
    }

    $ikm = hash_hkdf('sha256', $compartilhado, 32, "WebPush: info\0" . $publicaNavegador . $publicaLocal, $segredoAuth);
    $sal = $sal ?? random_bytes(16);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $sal);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $sal);

    $tag = '';
    $cifrado = openssl_encrypt($conteudo . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
    if ($cifrado === false) {
        return null;
    }

    return $sal . pack('N', 4096) . chr(65) . $publicaLocal . $cifrado . $tag;
}

// ── Inscrições ──────────────────────────────────────────────────────────────────

/** Grava (ou atualiza) o navegador de um funcionário. Devolve null ou a frase do erro. */
function crmPushInscrever(PDO $pdo, int $funcionarioId, string $endpoint, string $p256dh, string $auth, string $navegador): ?string
{
    if (!crmPushEndpointValido($endpoint)) {
        return 'Este navegador usa um serviço de aviso que o CRM não conhece.';
    }
    if (strlen(crmB64urlDecodificar($p256dh)) !== 65 || strlen(crmB64urlDecodificar($auth)) !== 16) {
        return 'O navegador mandou chaves inválidas. Desligue e ligue o aviso de novo.';
    }

    $agora = crmAgora();
    $pdo->prepare(
        'INSERT INTO crm_push (funcionario_id, endpoint, endpoint_hash, p256dh, auth, navegador, criado_em, atualizado_em)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE funcionario_id = VALUES(funcionario_id), p256dh = VALUES(p256dh), auth = VALUES(auth),
            navegador = VALUES(navegador), atualizado_em = VALUES(atualizado_em), falhas = 0'
    )->execute([$funcionarioId, $endpoint, hash('sha256', $endpoint), $p256dh, $auth, mb_substr($navegador, 0, 120), $agora, $agora]);

    return null;
}

function crmPushCancelar(PDO $pdo, string $endpoint, ?int $funcionarioId = null): void
{
    $sql = 'DELETE FROM crm_push WHERE endpoint_hash = ?' . ($funcionarioId !== null ? ' AND funcionario_id = ?' : '');
    $pdo->prepare($sql)->execute($funcionarioId !== null ? [hash('sha256', $endpoint), $funcionarioId] : [hash('sha256', $endpoint)]);
}

/** Nome curto do aparelho a partir do User-Agent ("Chrome no Android", "Safari no iPhone"...). */
function crmPushNomeNavegador(string $userAgent): string
{
    $sistema = match (true) {
        str_contains($userAgent, 'iPhone') => 'iPhone',
        str_contains($userAgent, 'iPad') => 'iPad',
        str_contains($userAgent, 'Android') => 'Android',
        str_contains($userAgent, 'Windows') => 'Windows',
        str_contains($userAgent, 'Mac OS') => 'Mac',
        str_contains($userAgent, 'Linux') => 'Linux',
        default => 'computador',
    };
    $navegador = match (true) {
        str_contains($userAgent, 'Edg/') => 'Edge',
        str_contains($userAgent, 'SamsungBrowser') => 'Samsung Internet',
        str_contains($userAgent, 'OPR/') => 'Opera',
        str_contains($userAgent, 'Firefox') => 'Firefox',
        str_contains($userAgent, 'Chrome') || str_contains($userAgent, 'CriOS') => 'Chrome',
        str_contains($userAgent, 'Safari') => 'Safari',
        default => 'Navegador',
    };

    return $navegador . ' no ' . $sistema;
}

function crmPushInscricoesDe(PDO $pdo, int $funcionarioId): array
{
    $stmt = $pdo->prepare('SELECT id, navegador, criado_em, ultimo_envio_em, falhas FROM crm_push WHERE funcionario_id = ? ORDER BY atualizado_em DESC');
    $stmt->execute([$funcionarioId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// ── Envio ───────────────────────────────────────────────────────────────────────

/**
 * Manda o aviso para as inscrições escolhidas (curl em paralelo, até 5 s).
 * $aviso: titulo, corpo, url, tag. Devolve ['enviados' => n, 'falhas' => n].
 */
function crmPushEnviar(PDO $pdo, array $inscricoes, array $aviso): array
{
    $resultado = ['enviados' => 0, 'falhas' => 0];
    if ($inscricoes === [] || !function_exists('curl_multi_init')) {
        return $resultado;
    }
    $vapid = crmPushVapid($pdo);
    if ($vapid === null) {
        return $resultado;
    }

    $assunto = crmAjuste($pdo, 'push_assunto');
    if (!preg_match('#^https://#', $assunto)) {
        $assunto = 'https://' . ((string) ($_SERVER['HTTP_HOST'] ?? '') !== '' && preg_match('/^[A-Za-z0-9.-]+$/', (string) $_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost');
    }

    $conteudo = json_encode([
        'titulo' => mb_substr((string) ($aviso['titulo'] ?? 'CRM'), 0, 80),
        'corpo' => mb_substr((string) ($aviso['corpo'] ?? ''), 0, 160),
        'url' => (string) ($aviso['url'] ?? 'crm.php'),
        'tag' => (string) ($aviso['tag'] ?? 'crm'),
        'tipo' => (string) ($aviso['tipo'] ?? 'mensagem'),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $multi = curl_multi_init();
    $pedidos = [];
    foreach ($inscricoes as $inscricao) {
        $corpo = crmPushCifrar($conteudo, (string) $inscricao['p256dh'], (string) $inscricao['auth']);
        $autorizacao = crmPushAutorizacao($vapid, (string) $inscricao['endpoint'], $assunto);
        if ($corpo === null || $autorizacao === null || !crmPushEndpointValido((string) $inscricao['endpoint'])) {
            $resultado['falhas']++;
            continue;
        }
        $ch = curl_init((string) $inscricao['endpoint']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $corpo,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => [
                'Authorization: ' . $autorizacao,
                'Content-Encoding: aes128gcm',
                'Content-Type: application/octet-stream',
                'TTL: 86400',
                'Urgency: high',
                'Topic: ' . substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($aviso['tag'] ?? 'crm')), 0, 32),
            ],
        ]);
        curl_multi_add_handle($multi, $ch);
        $pedidos[] = [$ch, (int) $inscricao['id']];
    }

    do {
        $status = curl_multi_exec($multi, $ativos);
        if ($ativos) {
            curl_multi_select($multi, 1.0);
        }
    } while ($ativos && $status === CURLM_OK);

    $agora = crmAgora();
    foreach ($pedidos as [$ch, $id]) {
        $http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($http >= 200 && $http < 300) {
            $resultado['enviados']++;
            $pdo->prepare('UPDATE crm_push SET ultimo_envio_em = ?, falhas = 0 WHERE id = ?')->execute([$agora, $id]);
        } elseif ($http === 404 || $http === 410) {
            // O navegador cancelou o aviso (desinstalou, limpou os dados): a inscrição não vale mais.
            $resultado['falhas']++;
            $pdo->prepare('DELETE FROM crm_push WHERE id = ?')->execute([$id]);
        } else {
            $resultado['falhas']++;
            $pdo->prepare('UPDATE crm_push SET falhas = falhas + 1 WHERE id = ?')->execute([$id]);
            Logger::warn('CRM push: serviço de aviso recusou', ['action' => 'crm_push_falhou', 'http' => $http, 'inscricao' => $id]);
        }
        curl_multi_remove_handle($multi, $ch);
        curl_close($ch);
    }
    curl_multi_close($multi);
    $pdo->prepare('DELETE FROM crm_push WHERE falhas >= ?')->execute([CRM_PUSH_FALHAS_MAXIMAS]);

    return $resultado;
}

/** Inscrições de um funcionário (ou de todos, se null). */
function crmPushInscricoes(PDO $pdo, ?int $funcionarioId): array
{
    if ($funcionarioId !== null) {
        $stmt = $pdo->prepare('SELECT * FROM crm_push WHERE funcionario_id = ?');
        $stmt->execute([$funcionarioId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    return $pdo->query('SELECT * FROM crm_push')->fetchAll(PDO::FETCH_ASSOC);
}

/** Nome do contato no aviso (o webhook não carrega o CrmTela.php). */
function crmPushNomeContato(array $conversa, ?array $cliente): string
{
    foreach ([$cliente['nome'] ?? '', $conversa['nome_contato'] ?? '', $conversa['telefone'] ?? ''] as $nome) {
        if (trim((string) $nome) !== '') {
            return trim((string) $nome);
        }
    }

    return !empty($conversa['usuario_social']) ? '@' . $conversa['usuario_social'] : 'Contato';
}

/** Aviso de mensagem nova do cliente. Nunca quebra o webhook: qualquer erro vai só para o log. */
function crmPushMensagemNova(PDO $pdo, array $conversa, array $dados): void
{
    try {
        $atraso = crmSegundosDesde($dados['criado_em'] ?? null);
        if ($atraso !== null && $atraso > CRM_PUSH_ATRASO_MAXIMO) {
            return;
        }
        $atual = crmBuscarConversa($pdo, (int) $conversa['id']) ?? $conversa;
        $responsavel = (int) ($atual['responsavel_id'] ?? 0);
        $inscricoes = crmPushInscricoes($pdo, $responsavel > 0 ? $responsavel : null);
        if ($inscricoes === []) {
            return;
        }
        $cliente = !empty($atual['cliente_id']) ? crmBuscarCliente($pdo, (int) $atual['cliente_id']) : null;
        $nome = crmPushNomeContato($atual, $cliente);

        crmPushEnviar($pdo, $inscricoes, [
            'titulo' => $nome . ' · ' . (CRM_CANAIS[$atual['canal']] ?? 'CRM'),
            'corpo' => crmPreviaMensagem($dados),
            'url' => 'crm.php?c=' . (int) $atual['id'],
            'tag' => 'crm-' . (int) $atual['id'],
        ]);
    } catch (Throwable $e) {
        Logger::error('CRM push: falha ao avisar mensagem nova', ['action' => 'crm_push_erro', 'erro' => $e->getMessage()]);
    }
}
