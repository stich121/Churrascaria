<?php
// Cliente da Graph API da Meta usado pelo CRM (WhatsApp Cloud API, Messenger e Instagram).
// Baseado no CRM do Projeto-X (modules/whatsapp/graph-client.ts e modules/meta-pages/graph-client.ts):
// - o telefone, o destinatario e o texto vao sempre no corpo, nunca na URL nem no log;
// - o erro bruto da Meta (que pode citar IDs da conta) nunca vai para a tela: vira uma frase curta;
// - redirecionamento nao e seguido e ha tempo limite em toda chamada.
// As credenciais vem do config.php (fora da public_html) por crmConfig(), em lib/Crm.php.

/**
 * Faz uma chamada a Graph API. $caminho e relativo a versao (ex.: "123/messages").
 * Devolve ['status' => int (0 = sem resposta), 'corpo' => array|null].
 */
function metaRequisicao(string $metodo, string $caminho, string $token, ?array $json = null, int $timeout = 15): array
{
    $config = crmConfig();
    $url = $config['graph_base'] . '/' . $config['graph_version'] . '/' . ltrim($caminho, '/');

    return metaRequisicaoUrl($metodo, $url, $token, $json, $timeout);
}

function metaRequisicaoUrl(string $metodo, string $url, string $token, ?array $json = null, int $timeout = 15): array
{
    if (!function_exists('curl_init')) {
        return ['status' => 0, 'corpo' => null];
    }

    $cabecalhos = ['Authorization: Bearer ' . $token, 'Accept: application/json'];
    $ch = curl_init($url);
    $opcoes = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CUSTOMREQUEST => $metodo,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
    ];

    if ($json !== null) {
        $cabecalhos[] = 'Content-Type: application/json';
        $opcoes[CURLOPT_POSTFIELDS] = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    $opcoes[CURLOPT_HTTPHEADER] = $cabecalhos;
    curl_setopt_array($ch, $opcoes);
    $resposta = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($resposta === false) {
        return ['status' => 0, 'corpo' => null];
    }

    $corpo = json_decode((string) $resposta, true);

    return ['status' => $status, 'corpo' => is_array($corpo) ? $corpo : null];
}

/**
 * POST multipart (envio de arquivo). $campos: texto ou ['conteudo' => ..., 'mime' => ..., 'nome' => ...] para o arquivo.
 * O arquivo vai da memória (CURLStringFile) ou, em PHP antigo, por um arquivo temporário apagado logo depois.
 */
function metaRequisicaoMultipart(string $caminho, string $token, array $campos, int $timeout = 60): array
{
    if (!function_exists('curl_init')) {
        return ['status' => 0, 'corpo' => null];
    }

    $config = crmConfig();
    $url = $config['graph_base'] . '/' . $config['graph_version'] . '/' . ltrim($caminho, '/');
    $temporarios = [];
    $corpo = [];
    foreach ($campos as $nome => $valor) {
        if (is_array($valor)) {
            if (class_exists('CURLStringFile')) {
                $corpo[$nome] = new CURLStringFile($valor['conteudo'], $valor['nome'], $valor['mime']);
            } else {
                $temporario = tempnam(sys_get_temp_dir(), 'crm');
                file_put_contents($temporario, $valor['conteudo']);
                $temporarios[] = $temporario;
                $corpo[$nome] = new CURLFile($temporario, $valor['mime'], $valor['nome']);
            }
        } else {
            $corpo[$nome] = (string) $valor;
        }
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $corpo,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Accept: application/json'],
    ]);
    $resposta = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    foreach ($temporarios as $temporario) {
        @unlink($temporario);
    }

    if ($resposta === false) {
        return ['status' => 0, 'corpo' => null];
    }
    $json = json_decode((string) $resposta, true);

    return ['status' => $status, 'corpo' => is_array($json) ? $json : null];
}

/** Código de erro da Meta (error.code) de uma resposta, se houver. */
function metaCodigoErro(?array $corpo): ?int
{
    $codigo = $corpo['error']['code'] ?? null;

    return is_numeric($codigo) ? (int) $codigo : null;
}

/**
 * Frase curta em português para uma falha de envio (mesma tabela do Projeto-X,
 * shared/whatsapp/error-codes.ts). Nunca devolve a mensagem bruta da Meta.
 */
function metaErroAmigavel(int $status, ?int $codigo): string
{
    $limite = [4, 17, 32, 613, 80007, 130429, 131048, 131049, 131056];
    $indisponivel = [131021, 131026, 131030];

    if ($status === 0) {
        return 'Não foi possível falar com a Meta agora. Tente de novo.';
    }
    if ($codigo === 131047) {
        return 'Passou o prazo de 24 horas: só é possível enviar um modelo aprovado.';
    }
    if ($codigo !== null && in_array($codigo, $indisponivel, true)) {
        return 'Este número não pode receber mensagens pelo WhatsApp.';
    }
    if ($status === 429 || ($codigo !== null && in_array($codigo, $limite, true))) {
        return 'A Meta limitou o envio por excesso de mensagens. Aguarde um pouco.';
    }
    if ($codigo !== null && $codigo >= 132000 && $codigo <= 132999) {
        return 'O modelo foi recusado pela Meta (confira o nome, o idioma e as variáveis).';
    }
    if ($codigo === 10 && $status !== 401) {
        return 'O app da Meta não tem permissão para esta ação (ou a janela da conversa fechou).';
    }
    if ($status === 401 || $codigo === 190) {
        return 'O token de acesso da Meta venceu ou foi recusado. Troque no config.php.';
    }
    if ($status === 403 || $codigo === 368 || ($codigo !== null && $codigo >= 200 && $codigo <= 299)) {
        return 'O app da Meta não tem permissão para esta ação.';
    }
    if ($codigo === 551 || $codigo === 2018278 || $codigo === 2534022) {
        return 'Fora do prazo para responder esta pessoa pela Página.';
    }

    return 'A Meta recusou o envio. Veja os detalhes nos Logs.';
}

/**
 * Códigos da Meta que significam "devagar" para o número inteiro: o envio em lote para e continua depois.
 * (131049 e 131056 são limites por destinatário: o lote segue para os outros.)
 */
const META_CODIGOS_LIMITE = [4, 17, 32, 613, 80007, 130429, 131048];

/**
 * Resultado padronizado de um envio:
 * ['ok' => bool, 'id' => ?string, 'erro' => ?string, 'simulado' => bool, 'codigo' => ?int, 'http' => int].
 */
function metaResultadoEnvio(array $resposta, string $campoId): array
{
    $corpo = $resposta['corpo'];
    $id = $campoId === 'whatsapp' ? ($corpo['messages'][0]['id'] ?? null) : ($corpo['message_id'] ?? null);

    if ($resposta['status'] >= 200 && $resposta['status'] < 300 && is_string($id) && $id !== '') {
        return ['ok' => true, 'id' => $id, 'erro' => null, 'simulado' => false, 'codigo' => null, 'http' => $resposta['status']];
    }

    $codigo = metaCodigoErro($corpo);
    Logger::warn('Meta recusou o envio do CRM', [
        'action' => 'crm_envio_falhou',
        'http_status' => $resposta['status'],
        'meta_code' => $codigo,
        'meta_subcode' => $corpo['error']['error_subcode'] ?? null,
    ]);

    return [
        'ok' => false,
        'id' => null,
        'erro' => metaErroAmigavel($resposta['status'], $codigo),
        'simulado' => false,
        'codigo' => $codigo,
        'http' => $resposta['status'],
    ];
}

function metaSimularEnvio(): array
{
    return ['ok' => true, 'id' => 'simulado.' . bin2hex(random_bytes(12)), 'erro' => null, 'simulado' => true, 'codigo' => null, 'http' => 200];
}

/** O envio falhou porque a Meta pediu para ir mais devagar (limite de envio)? */
function metaErroDeLimite(array $resultado): bool
{
    return !$resultado['ok'] && (($resultado['http'] ?? 0) === 429 || in_array($resultado['codigo'] ?? null, META_CODIGOS_LIMITE, true));
}

// ── WhatsApp Cloud API ──────────────────────────────────────────────────────────

function metaWaEnviar(array $payload): array
{
    $config = crmConfig();
    if (!crmWhatsappConfigurado()) {
        return metaSimularEnvio();
    }

    $payload = array_merge(['messaging_product' => 'whatsapp', 'recipient_type' => 'individual'], $payload);
    $resposta = metaRequisicao('POST', $config['wa_phone_number_id'] . '/messages', $config['wa_token'], $payload);

    return metaResultadoEnvio($resposta, 'whatsapp');
}

/** $citar: wamid da mensagem que a resposta cita (o cliente vê o balão citado, como no app). */
function metaWaEnviarTexto(string $paraDigitos, string $texto, ?string $citar = null): array
{
    return metaWaEnviar([
        'to' => $paraDigitos,
        'type' => 'text',
        'text' => ['preview_url' => false, 'body' => $texto],
    ] + metaWaContexto($citar));
}

/** Campo "context" da resposta citando uma mensagem (vazio quando não cita nada). */
function metaWaContexto(?string $citar): array
{
    return $citar !== null && $citar !== '' ? ['context' => ['message_id' => $citar]] : [];
}

/**
 * Mensagem interativa pelo WhatsApp (dentro da janela de 24 h):
 * - até 3 opções: botões diretos de toque rápido (type=button, título máx. 20 caracteres);
 * - 4 a 10 opções: menu em lista (type=list, título máx. 24 e descrição máx. 72 caracteres).
 */
function metaWaEnviarInterativo(string $paraDigitos, string $texto, array $opcoes, string $tituloBotaoLista = 'Ver opções', ?string $citar = null): array
{
    $opcoes = array_values($opcoes);
    if (count($opcoes) <= 3) {
        $botoes = [];
        foreach ($opcoes as $op) {
            $botoes[] = [
                'type' => 'reply',
                'reply' => [
                    'id' => mb_substr((string) $op['id'], 0, 256),
                    'title' => mb_substr((string) $op['titulo'], 0, 20),
                ],
            ];
        }
        $interativo = [
            'type' => 'button',
            'body' => ['text' => mb_substr($texto, 0, 1024)],
            'action' => ['buttons' => $botoes],
        ];
    } else {
        $linhas = [];
        foreach (array_slice($opcoes, 0, 10) as $op) {
            $linha = [
                'id' => mb_substr((string) $op['id'], 0, 200),
                'title' => mb_substr((string) $op['titulo'], 0, 24),
            ];
            if (!empty($op['descricao'])) {
                $linha['description'] = mb_substr((string) $op['descricao'], 0, 72);
            }
            $linhas[] = $linha;
        }
        $interativo = [
            'type' => 'list',
            'body' => ['text' => mb_substr($texto, 0, 1024)],
            'action' => [
                'button' => mb_substr($tituloBotaoLista, 0, 20),
                'sections' => [['title' => 'Opções', 'rows' => $linhas]],
            ],
        ];
    }

    return metaWaEnviar([
        'to' => $paraDigitos,
        'type' => 'interactive',
        'interactive' => $interativo,
    ] + metaWaContexto($citar));
}

/**
 * Reação com emoji a uma mensagem da conversa (qualquer emoji). $emoji vazio tira a reação.
 * A Meta só aceita dentro das 24 h da última mensagem do cliente e para mensagens de até 30 dias.
 */
function metaWaEnviarReacao(string $paraDigitos, string $mensagemMetaId, string $emoji): array
{
    return metaWaEnviar([
        'to' => $paraDigitos,
        'type' => 'reaction',
        'reaction' => ['message_id' => $mensagemMetaId, 'emoji' => $emoji],
    ]);
}

/**
 * Modelo aprovado. $payloads = [índice do botão => texto]: o que volta no webhook quando a pessoa toca
 * num botão de resposta rápida (o CRM usa "crm:reserva:<id>:<índice>" para saber de qual reserva é).
 */
function metaWaEnviarTemplate(string $paraDigitos, string $nome, string $idioma, array $variaveis, array $payloads = []): array
{
    $template = ['name' => $nome, 'language' => ['code' => $idioma]];
    $componentes = [];
    if ($variaveis !== []) {
        $componentes[] = [
            'type' => 'body',
            'parameters' => array_map(fn ($texto) => ['type' => 'text', 'text' => (string) $texto], array_values($variaveis)),
        ];
    }
    foreach ($payloads as $indice => $payload) {
        $componentes[] = [
            'type' => 'button',
            'sub_type' => 'quick_reply',
            'index' => (string) (int) $indice,
            'parameters' => [['type' => 'payload', 'payload' => (string) $payload]],
        ];
    }
    if ($componentes !== []) {
        $template['components'] = $componentes;
    }

    return metaWaEnviar(['to' => $paraDigitos, 'type' => 'template', 'template' => $template]);
}

/**
 * Arquivo pelo WhatsApp: sobe para a Meta (/media, devolve um id) e manda a mensagem com esse id.
 * $tipo: image, sticker, audio, video ou document. A legenda só vale para foto, vídeo e documento.
 */
function metaWaEnviarArquivo(string $paraDigitos, string $tipo, string $conteudo, string $mime, string $nome, string $legenda, ?string $citar = null): array
{
    $config = crmConfig();
    if (!crmWhatsappConfigurado()) {
        return metaSimularEnvio();
    }

    $subida = metaRequisicaoMultipart($config['wa_phone_number_id'] . '/media', $config['wa_token'], [
        'messaging_product' => 'whatsapp',
        'type' => $mime,
        'file' => ['conteudo' => $conteudo, 'mime' => $mime, 'nome' => $nome],
    ]);
    $midiaId = $subida['corpo']['id'] ?? null;
    if ($subida['status'] < 200 || $subida['status'] >= 300 || !is_string($midiaId) || $midiaId === '') {
        return metaResultadoEnvio($subida, 'whatsapp'); // falha: vira a frase amigável e o log
    }

    $parte = ['id' => $midiaId];
    if ($legenda !== '' && in_array($tipo, ['image', 'video', 'document'], true)) {
        $parte['caption'] = $legenda;
    }
    if ($tipo === 'document') {
        $parte['filename'] = $nome;
    }

    return metaWaEnviar(['to' => $paraDigitos, 'type' => $tipo, $tipo => $parte] + metaWaContexto($citar));
}

/** Dados do número conectado (nome verificado, número e qualidade) ou ['erro' => ...]. */
function metaWaNumeroInfo(): array
{
    $config = crmConfig();
    $resposta = metaRequisicao('GET', $config['wa_phone_number_id'] . '?fields=display_phone_number,verified_name,quality_rating', $config['wa_token'], null, 10);

    if ($resposta['status'] !== 200 || !is_array($resposta['corpo'])) {
        return ['erro' => metaErroAmigavel($resposta['status'], metaCodigoErro($resposta['corpo']))];
    }

    return $resposta['corpo'];
}

/** Todos os modelos da conta (WABA), seguindo a paginação só dentro da mesma origem. */
function metaWaListarTemplates(): array
{
    $config = crmConfig();
    $url = $config['graph_base'] . '/' . $config['graph_version'] . '/' . rawurlencode($config['wa_waba_id'])
        . '/message_templates?fields=name,language,category,status,components&limit=100';
    $origem = parse_url($config['graph_base'], PHP_URL_HOST);
    $modelos = [];

    for ($pagina = 0; $url !== null && $pagina < 20; $pagina++) {
        $resposta = metaRequisicaoUrl('GET', $url, $config['wa_token'], null, 20);
        if ($resposta['status'] !== 200 || !is_array($resposta['corpo'])) {
            return ['erro' => metaErroAmigavel($resposta['status'], metaCodigoErro($resposta['corpo']))];
        }

        foreach ($resposta['corpo']['data'] ?? [] as $item) {
            if (is_array($item)) {
                $modelos[] = $item;
            }
        }

        $proxima = $resposta['corpo']['paging']['next'] ?? null;
        $url = is_string($proxima) && parse_url($proxima, PHP_URL_HOST) === $origem ? $proxima : null;
    }

    return ['modelos' => $modelos];
}

/** URL temporária de um arquivo recebido pelo WhatsApp (o webhook só traz o id). */
function metaWaUrlMidia(string $midiaId): ?string
{
    $config = crmConfig();
    $resposta = metaRequisicao('GET', rawurlencode($midiaId), $config['wa_token'], null, 10);
    $url = $resposta['corpo']['url'] ?? null;

    return $resposta['status'] === 200 && is_string($url) ? $url : null;
}

// ── Página do Facebook (Messenger) e Instagram ──────────────────────────────────

/**
 * Texto pela Send API da Página. $humanAgent: resposta de uma pessoa entre 24 h e 7 dias depois da
 * última mensagem do cliente, com a etiqueta HUMAN_AGENT (nunca usar em mensagem automática).
 */
function metaPaginaEnviarTexto(string $destinatario, string $texto, bool $humanAgent, ?string $citar = null): array
{
    if (!crmPaginaConfigurada()) {
        return metaSimularEnvio();
    }

    $payload = [
        'recipient' => ['id' => $destinatario],
        'messaging_type' => $humanAgent ? 'MESSAGE_TAG' : 'RESPONSE',
        'message' => ['text' => $texto],
    ];
    if ($humanAgent) {
        $payload['tag'] = 'HUMAN_AGENT';
    }

    return metaPaginaEnviarCitando($payload, $citar);
}

/** Mensagem com botões de resposta rápida (quick_replies) pelo Messenger ou Instagram. */
function metaPaginaEnviarQuickReplies(string $destinatario, string $texto, array $opcoes, bool $humanAgent): array
{
    if (!crmPaginaConfigurada()) {
        return metaSimularEnvio();
    }

    $quickReplies = [];
    foreach (array_slice(array_values($opcoes), 0, 10) as $op) {
        $quickReplies[] = [
            'content_type' => 'text',
            'title' => mb_substr((string) $op['titulo'], 0, 20),
            'payload' => mb_substr((string) $op['id'], 0, 200),
        ];
    }

    $payload = [
        'recipient' => ['id' => $destinatario],
        'messaging_type' => $humanAgent ? 'MESSAGE_TAG' : 'RESPONSE',
        'message' => ['text' => mb_substr($texto, 0, 2000), 'quick_replies' => $quickReplies],
    ];
    if ($humanAgent) {
        $payload['tag'] = 'HUMAN_AGENT';
    }

    return metaPaginaEnviarCitando($payload, null);
}

/**
 * Envia pela Send API da Página com "reply_to" (resposta citando uma mensagem). A Meta documenta o reply_to
 * para o Instagram; se a Página recusar (400), manda de novo sem a citação para a resposta não se perder.
 */
function metaPaginaEnviarCitando(array $payload, ?string $citar, int $timeout = 15): array
{
    $config = crmConfig();
    if ($citar !== null && $citar !== '') {
        $resposta = metaRequisicao('POST', $config['page_id'] . '/messages', $config['page_token'], $payload + ['reply_to' => ['mid' => $citar]], $timeout);
        if ($resposta['status'] !== 400) {
            return metaResultadoEnvio($resposta, 'pagina');
        }
        Logger::warn('Meta recusou a resposta citando; enviada sem a citação', ['action' => 'crm_citacao_recusada', 'codigo' => metaCodigoErro($resposta['corpo'] ?? null)]);
    }

    return metaResultadoEnvio(metaRequisicao('POST', $config['page_id'] . '/messages', $config['page_token'], $payload, $timeout), 'pagina');
}

/**
 * Reação no Instagram (sender_action react/unreact). A API do Instagram só tem a reação "love" (❤️);
 * a do Messenger não deixa a Página reagir. A Meta responde só com o recipient_id (sem id de mensagem).
 */
function metaInstagramReagir(string $destinatario, string $mensagemMetaId, bool $reagir): array
{
    $config = crmConfig();
    if (!crmPaginaConfigurada()) {
        return metaSimularEnvio();
    }

    $payload = [
        'recipient' => ['id' => $destinatario],
        'sender_action' => $reagir ? 'react' : 'unreact',
        'payload' => $reagir ? ['message_id' => $mensagemMetaId, 'reaction' => 'love'] : ['message_id' => $mensagemMetaId],
    ];
    $resposta = metaRequisicao('POST', $config['page_id'] . '/messages', $config['page_token'], $payload);

    if ($resposta['status'] >= 200 && $resposta['status'] < 300) {
        return ['ok' => true, 'id' => null, 'erro' => null, 'simulado' => false, 'codigo' => null, 'http' => $resposta['status']];
    }

    return metaResultadoEnvio($resposta, 'pagina');
}

/** Tipo de anexo da Send API (Messenger/Instagram): figurinha vai como imagem e documento como file. */
function metaPaginaTipoAnexo(string $tipo): string
{
    return ['image' => 'image', 'sticker' => 'image', 'audio' => 'audio', 'video' => 'video'][$tipo] ?? 'file';
}

/** Arquivo pelo Messenger, enviado junto na mesma chamada (multipart, campo filedata). */
function metaPaginaEnviarArquivo(string $destinatario, string $tipo, string $conteudo, string $mime, string $nome, bool $humanAgent): array
{
    $config = crmConfig();
    if (!crmPaginaConfigurada()) {
        return metaSimularEnvio();
    }

    $campos = [
        'recipient' => json_encode(['id' => $destinatario]),
        'messaging_type' => $humanAgent ? 'MESSAGE_TAG' : 'RESPONSE',
        'message' => json_encode(['attachment' => ['type' => metaPaginaTipoAnexo($tipo), 'payload' => ['is_reusable' => false]]]),
        'filedata' => ['conteudo' => $conteudo, 'mime' => $mime, 'nome' => $nome],
    ];
    if ($humanAgent) {
        $campos['tag'] = 'HUMAN_AGENT';
    }

    return metaResultadoEnvio(metaRequisicaoMultipart($config['page_id'] . '/messages', $config['page_token'], $campos), 'pagina');
}

/** Arquivo pelo Instagram: a Meta busca o arquivo no link (público, de uso temporário). */
function metaPaginaEnviarArquivoPorLink(string $destinatario, string $tipo, string $url, bool $humanAgent, ?string $citar = null): array
{
    if (!crmPaginaConfigurada()) {
        return metaSimularEnvio();
    }

    $payload = [
        'recipient' => ['id' => $destinatario],
        'messaging_type' => $humanAgent ? 'MESSAGE_TAG' : 'RESPONSE',
        'message' => ['attachment' => ['type' => metaPaginaTipoAnexo($tipo), 'payload' => ['url' => $url]]],
    ];
    if ($humanAgent) {
        $payload['tag'] = 'HUMAN_AGENT';
    }

    return metaPaginaEnviarCitando($payload, $citar, 60);
}

/** Nome da Página e o Instagram profissional ligado a ela, ou ['erro' => ...]. */
function metaPaginaInfo(): array
{
    $config = crmConfig();
    $resposta = metaRequisicao('GET', $config['page_id'] . '?fields=name,instagram_business_account{id,username}', $config['page_token'], null, 10);

    if ($resposta['status'] !== 200 || !is_array($resposta['corpo'])) {
        return ['erro' => metaErroAmigavel($resposta['status'], metaCodigoErro($resposta['corpo']))];
    }

    return $resposta['corpo'];
}

/** Pede à Meta para mandar ao webhook as mensagens e os ecos da Página. */
function metaPaginaAssinarApp(): array
{
    $config = crmConfig();
    $resposta = metaRequisicao('POST', $config['page_id'] . '/subscribed_apps', $config['page_token'], [
        'subscribed_fields' => ['messages', 'message_echoes', 'message_reactions'],
    ], 10);

    if ($resposta['status'] === 200 && ($resposta['corpo']['success'] ?? false) === true) {
        return ['ok' => true];
    }

    return ['ok' => false, 'erro' => metaErroAmigavel($resposta['status'], metaCodigoErro($resposta['corpo']))];
}

/** Nome (e @usuario no Instagram) de quem escreveu para a Página; nulls se a Meta não disser. */
function metaPerfilSocial(string $idEscopo, string $canal): array
{
    $config = crmConfig();
    if (!crmPaginaConfigurada()) {
        return ['nome' => null, 'usuario' => null];
    }

    $campos = $canal === 'instagram' ? 'name,username' : 'first_name,last_name';
    $resposta = metaRequisicao('GET', rawurlencode($idEscopo) . '?fields=' . $campos, $config['page_token'], null, 4);
    $corpo = $resposta['status'] === 200 ? ($resposta['corpo'] ?? []) : [];

    $nome = trim((string) ($corpo['name'] ?? trim(($corpo['first_name'] ?? '') . ' ' . ($corpo['last_name'] ?? ''))));
    $usuario = trim((string) ($corpo['username'] ?? ''));

    return ['nome' => $nome !== '' ? $nome : null, 'usuario' => $usuario !== '' ? $usuario : null];
}

/**
 * Hosts de onde o CRM aceita baixar arquivos da Meta (sempre em HTTPS).
 * Evita que um endereço vindo do webhook leve o servidor a buscar algo na rede interna.
 */
function metaHostMidiaPermitido(string $url): bool
{
    $partes = parse_url($url);
    $host = strtolower((string) ($partes['host'] ?? ''));

    if (($partes['scheme'] ?? '') !== 'https' || $host === '') {
        return false;
    }

    foreach (['.fbcdn.net', '.fbsbx.com', '.cdninstagram.com', '.whatsapp.net', '.facebook.com'] as $sufixo) {
        if (str_ends_with($host, $sufixo)) {
            return true;
        }
    }

    return false;
}

/** Baixa um arquivo da Meta (até $limiteBytes). Devolve o conteúdo ou null. */
function metaBaixarArquivo(string $url, ?string $token, int $limiteBytes): ?string
{
    if (!metaHostMidiaPermitido($url) || !function_exists('curl_init')) {
        return null;
    }

    $conteudo = '';
    $estourou = false;
    $ch = curl_init($url);
    $cabecalhos = $token !== null ? ['Authorization: Bearer ' . $token] : [];
    curl_setopt_array($ch, [
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => array_merge($cabecalhos, ['User-Agent: CRM-Churrascaria/1.0']),
        CURLOPT_WRITEFUNCTION => function ($ch, $pedaco) use (&$conteudo, &$estourou, $limiteBytes) {
            if (strlen($conteudo) + strlen($pedaco) > $limiteBytes) {
                $estourou = true;

                return 0;
            }
            $conteudo .= $pedaco;

            return strlen($pedaco);
        },
    ]);
    curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return $status === 200 && !$estourou && $conteudo !== '' ? $conteudo : null;
}
