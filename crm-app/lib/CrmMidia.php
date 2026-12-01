<?php
// Fotos, figurinhas, áudios, vídeos e documentos do CRM (recebidos e enviados).
// - Cópia de cada arquivo em ../crm-midia/<id da mensagem>.bin (FORA da public_html). Recebido: baixado da
//   Meta na primeira vez que alguém abre (a Meta apaga depois de um tempo). Enviado: gravado no envio.
// - Envio: WhatsApp sobe o arquivo para a Meta (/media) e manda o id; Messenger manda o arquivo junto
//   (multipart); Instagram só aceita link, então o arquivo fica num endereço público de uso único
//   (crm-arquivo.php?t=<48 letras aleatórias>, vale 24 h) só pelo tempo de a Meta buscar.
// - O tipo do arquivo vem sempre do conteúdo (finfo), nunca do nome nem do que o navegador disse.

const CRM_MIDIA_TIPOS = [
    'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
    'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/aac' => 'aac', 'audio/amr' => 'amr',
    'audio/wav' => 'wav', 'audio/webm' => 'webm',
    'video/mp4' => 'mp4', 'video/3gpp' => '3gp',
    'application/pdf' => 'pdf', 'text/plain' => 'txt',
    'application/msword' => 'doc', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    'application/vnd.ms-excel' => 'xls', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
];
const CRM_MIDIA_LIMITE = 100 * 1024 * 1024;      // maior arquivo que o CRM baixa da Meta
const CRM_MIDIA_PUBLICA_SEGUNDOS = 86400;        // link do Instagram vale 24 h

const CRM_MIDIA_ROTULOS = [
    'image' => 'Imagem', 'sticker' => 'Figurinha', 'audio' => 'Áudio', 'video' => 'Vídeo',
    'document' => 'Documento', 'file' => 'Arquivo',
];

/**
 * O que cada canal aceita no envio: tipo => [mimes aceitos, tamanho máximo em bytes].
 * Valores das documentações da Meta (WhatsApp Cloud API "Supported media types", Messenger Send API e
 * Instagram Messaging). Figurinha no Messenger/Instagram vai como imagem (a API deles não envia figurinha).
 */
function crmMidiaRegras(string $canal): array
{
    $mb = 1024 * 1024;
    $documentos = ['application/pdf', 'text/plain', 'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];

    if ($canal === 'whatsapp') {
        return [
            'image' => [['image/jpeg', 'image/png'], 5 * $mb],
            'sticker' => [['image/webp'], 500 * 1024],
            'audio' => [['audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/aac', 'audio/amr'], 16 * $mb],
            'video' => [['video/mp4', 'video/3gpp'], 16 * $mb],
            'document' => [$documentos, 25 * $mb],
        ];
    }
    if ($canal === 'instagram') {
        return [
            'image' => [['image/jpeg', 'image/png', 'image/gif'], 8 * $mb],
            'sticker' => [['image/png', 'image/jpeg', 'image/gif'], 8 * $mb],
            'audio' => [['audio/mp4', 'audio/aac', 'audio/wav'], 25 * $mb],
            'video' => [['video/mp4'], 25 * $mb],
        ];
    }

    return [ // messenger
        'image' => [['image/jpeg', 'image/png', 'image/gif', 'image/webp'], 25 * $mb],
        'sticker' => [['image/webp', 'image/png', 'image/gif'], 25 * $mb],
        'audio' => [['audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/aac', 'audio/wav'], 25 * $mb],
        'video' => [['video/mp4'], 25 * $mb],
        'document' => [$documentos, 25 * $mb],
    ];
}

function crmMidiaPasta(string $sub = ''): string
{
    require_once dirname(__DIR__) . '/pasta-privada.php';

    return CRM_PASTA_PRIVADA . '/crm-midia' . ($sub !== '' ? '/' . $sub : '');
}

function crmMidiaArquivoCache(int $mensagemId): string
{
    return crmMidiaPasta() . '/' . $mensagemId . '.bin';
}

function crmMidiaGarantirPasta(string $pasta): bool
{
    return (is_dir($pasta) || @mkdir($pasta, 0750, true)) && is_writable($pasta);
}

/**
 * Tipo de um conteúdo (finfo), já ajustado: ogg/opus vira audio/ogg, wav vira audio/wav e
 * mp4 só de áudio (m4a) vira audio/mp4 quando $comoAudio. Devolve null se não estiver na lista.
 */
function crmMidiaMime(string $conteudo, bool $comoAudio = false): ?string
{
    if (!class_exists('finfo')) {
        return null;
    }

    $mime = strtolower((string) (new finfo(FILEINFO_MIME_TYPE))->buffer($conteudo));
    $apelidos = [
        'application/ogg' => 'audio/ogg', 'video/ogg' => 'audio/ogg', 'audio/x-wav' => 'audio/wav', 'audio/wave' => 'audio/wav',
        'audio/vnd.wave' => 'audio/wav', 'audio/x-m4a' => 'audio/mp4', 'audio/x-hx-aac-adts' => 'audio/aac', 'audio/mp3' => 'audio/mpeg',
        'video/webm' => 'audio/webm', 'image/jpg' => 'image/jpeg',
    ];
    $mime = $apelidos[$mime] ?? $mime;
    if ($comoAudio && $mime === 'video/mp4') {
        $mime = 'audio/mp4';
    }
    // Arquivos do Office mais novos às vezes saem como zip no finfo.
    if ($mime === 'application/zip' || $mime === 'application/octet-stream') {
        if (str_contains($conteudo, 'word/')) {
            $mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        } elseif (str_contains($conteudo, 'xl/')) {
            $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        }
    }

    return isset(CRM_MIDIA_TIPOS[$mime]) ? $mime : null;
}

/** Tipo de mensagem (image, audio, video, document) pelo mime. */
function crmMidiaTipoPorMime(string $mime): string
{
    foreach (['image/' => 'image', 'audio/' => 'audio', 'video/' => 'video'] as $prefixo => $tipo) {
        if (str_starts_with($mime, $prefixo)) {
            return $tipo;
        }
    }

    return 'document';
}

/**
 * Conteúdo do arquivo de uma mensagem: a cópia local ou, na primeira vez, baixado da Meta (e guardado).
 * Devolve null se não deu para buscar (expirou na Meta ou o CRM está em modo de teste).
 */
function crmMidiaConteudo(array $mensagem): ?string
{
    $arquivo = crmMidiaArquivoCache((int) $mensagem['id']);
    if (is_file($arquivo)) {
        $conteudo = file_get_contents($arquivo);
        if ($conteudo !== false) {
            return $conteudo;
        }
    }

    // Mensagem enviada pelo CRM: o arquivo nasceu aqui; se a cópia sumiu, não há onde buscar.
    if (($mensagem['direcao'] ?? '') === 'saida' && empty($mensagem['fora_do_sistema'])) {
        return null;
    }

    // O arquivo do WhatsApp só sai com o token do número que recebeu (conversa_conta vem do JOIN de quem chama).
    crmUsarConta('whatsapp', (string) ($mensagem['conversa_conta'] ?? ''));
    $config = crmConfig();
    $conteudo = null;
    if (!empty($mensagem['midia_id']) && crmWhatsappConfigurado()) {
        $url = metaWaUrlMidia((string) $mensagem['midia_id']);
        $conteudo = $url !== null ? metaBaixarArquivo($url, $config['wa_token'], CRM_MIDIA_LIMITE) : null;
    } elseif (!empty($mensagem['midia_url'])) {
        $conteudo = metaBaixarArquivo((string) $mensagem['midia_url'], null, CRM_MIDIA_LIMITE);
    }

    if ($conteudo !== null && crmMidiaGarantirPasta(crmMidiaPasta())) {
        @file_put_contents($arquivo, $conteudo);
    }

    return $conteudo;
}

/** Figurinhas recebidas ou enviadas (uma de cada, pelo conteúdo), da mais recente para a mais antiga. */
function crmFigurinhasRecentes(PDO $pdo, int $limite = 36): array
{
    $stmt = $pdo->query(
        "SELECT id, midia_id, midia_url, midia_mime, midia_nome, direcao, fora_do_sistema FROM crm_mensagens
          WHERE tipo = 'midia' AND midia_tipo = 'sticker' ORDER BY id DESC LIMIT 400"
    );
    $vistas = [];
    $figurinhas = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $mensagem) {
        $arquivo = crmMidiaArquivoCache((int) $mensagem['id']);
        // Chave: o conteúdo (se já está aqui) ou o id da Meta. A mesma figurinha mandada 10 vezes aparece 1.
        $chave = is_file($arquivo) ? 'h' . md5_file($arquivo) : 'm' . ($mensagem['midia_id'] ?: $mensagem['midia_url'] ?: $mensagem['id']);
        if (isset($vistas[$chave])) {
            continue;
        }
        $vistas[$chave] = true;
        $figurinhas[] = (int) $mensagem['id'];
        if (count($figurinhas) >= $limite) {
            break;
        }
    }

    return $figurinhas;
}

/** Converte uma figurinha (webp) em PNG para o Instagram, se o PHP tiver GD com webp. */
function crmMidiaWebpParaPng(string $conteudo): ?string
{
    if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) {
        return null;
    }
    $imagem = @imagecreatefromstring($conteudo);
    if ($imagem === false) {
        return null;
    }
    imagesavealpha($imagem, true);
    ob_start();
    imagepng($imagem);
    $png = (string) ob_get_clean();
    imagedestroy($imagem);

    return $png !== '' ? $png : null;
}

/** Endereço público do site (para o link que o Instagram busca). $CRM_URL_PUBLICA no config.php ganha. */
function crmUrlPublicaBase(): string
{
    $configurada = isset($GLOBALS['CRM_URL_PUBLICA']) && is_string($GLOBALS['CRM_URL_PUBLICA']) ? trim($GLOBALS['CRM_URL_PUBLICA']) : '';
    if (preg_match('#^https://[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~/-]*)?$#', $configurada)) {
        return rtrim($configurada, '/');
    }

    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if (!preg_match('/^[A-Za-z0-9.-]+(:\d+)?$/', $host)) {
        return '';
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $pasta = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');

    return ($https ? 'https' : 'http') . '://' . $host . $pasta;
}

/** Põe o arquivo no endereço público de 24 h e devolve o link (ou null). Apaga os vencidos. */
function crmMidiaPublicar(string $conteudo, string $mime): ?string
{
    $pasta = crmMidiaPasta('publico');
    $base = crmUrlPublicaBase();
    if ($base === '' || !crmMidiaGarantirPasta($pasta)) {
        return null;
    }

    foreach (glob($pasta . '/*') ?: [] as $antigo) {
        if (is_file($antigo) && filemtime($antigo) < time() - CRM_MIDIA_PUBLICA_SEGUNDOS) {
            @unlink($antigo);
        }
    }

    $token = bin2hex(random_bytes(24));
    $nome = $token . '.' . CRM_MIDIA_TIPOS[$mime];
    if (@file_put_contents($pasta . '/' . $nome, $conteudo) === false) {
        return null;
    }

    return $base . '/crm-arquivo.php?t=' . $nome;
}

/** Nome de arquivo seguro para mostrar e para o WhatsApp (documento). */
function crmMidiaNomeSeguro(string $nome, string $mime): string
{
    $nome = trim(preg_replace('/[^\p{L}\p{N}._ ()-]+/u', '_', $nome) ?? '');
    $nome = mb_substr($nome, 0, 120);
    $extensao = CRM_MIDIA_TIPOS[$mime];
    if ($nome === '' || $nome === '.' || $nome === '..') {
        $nome = 'arquivo';
    }
    if (strtolower(pathinfo($nome, PATHINFO_EXTENSION)) !== $extensao) {
        $nome .= '.' . $extensao;
    }

    return $nome;
}

/**
 * Envia um arquivo na conversa. $tipoPedido: 'auto' (pelo conteúdo), 'sticker' (figurinha) ou 'voz'
 * (áudio gravado no CRM). $legenda vai junto na foto/vídeo/documento do WhatsApp; no Messenger e no
 * Instagram (que não têm legenda) sai como texto logo depois.
 * Devolve ['ok' => bool, 'erro' => ?string, 'mensagem_id' => ?int].
 */
function crmEnviarMidia(PDO $pdo, array $conversa, string $conteudo, string $nomeOriginal, string $tipoPedido, string $legenda, array $autor, int $respostaA = 0): array
{
    $falha = fn (string $erro) => ['ok' => false, 'erro' => $erro, 'mensagem_id' => null];
    $canal = (string) $conversa['canal'];

    if ($conteudo === '') {
        return $falha('O arquivo chegou vazio. Tente de novo.');
    }
    if (!empty($conversa['descadastrado'])) {
        return $falha('Este contato pediu para não receber mensagens.');
    }
    $janela = crmJanela($conversa);
    if ($janela['estado'] === 'fechada') {
        return $falha($canal === 'whatsapp'
            ? 'Passou o prazo de 24 horas: arquivos só voltam a sair quando o cliente escrever de novo (antes, só modelo aprovado).'
            : 'Passou o prazo de 7 dias: só dá para responder quando a pessoa escrever de novo.');
    }
    $humanAgent = $janela['estado'] === 'human_agent';

    $mime = crmMidiaMime($conteudo, $tipoPedido === 'voz');
    if ($mime === null) {
        return $falha('Tipo de arquivo não aceito. Use foto (JPG/PNG), figurinha (WEBP), áudio (OGG, MP3, M4A), vídeo (MP4) ou PDF/Word/Excel.');
    }

    $tipo = $tipoPedido === 'sticker' ? 'sticker' : crmMidiaTipoPorMime($mime);
    $regras = crmMidiaRegras($canal);

    // Figurinha para o Instagram: só PNG/JPG/GIF. Converte o webp, se o servidor souber.
    if ($tipo === 'sticker' && $canal === 'instagram' && $mime === 'image/webp') {
        $png = crmMidiaWebpParaPng($conteudo);
        if ($png === null) {
            return $falha('O Instagram não aceita figurinha WEBP e este servidor não converte imagem. Envie como foto (PNG/JPG).');
        }
        $conteudo = $png;
        $mime = 'image/png';
    }

    if (!isset($regras[$tipo])) {
        return $falha('O ' . CRM_CANAIS[$canal] . ' não aceita ' . mb_strtolower(CRM_MIDIA_ROTULOS[$tipo] ?? 'este arquivo') . ' pela API.');
    }
    [$aceitos, $maximo] = $regras[$tipo];
    if (!in_array($mime, $aceitos, true)) {
        $nomesAceitos = implode(', ', array_map(fn ($m) => strtoupper(CRM_MIDIA_TIPOS[$m]), $aceitos));

        return $falha(($tipo === 'sticker' ? 'Figurinha' : (CRM_MIDIA_ROTULOS[$tipo] ?? 'Arquivo')) . ' em formato não aceito pelo ' . CRM_CANAIS[$canal] . '. Aceitos: ' . $nomesAceitos . '.');
    }
    if (strlen($conteudo) > $maximo) {
        return $falha(($tipo === 'sticker' ? 'Figurinha' : (CRM_MIDIA_ROTULOS[$tipo] ?? 'Arquivo')) . ' grande demais para o ' . CRM_CANAIS[$canal]
            . ' (máximo ' . crmMidiaTamanho($maximo) . ', o arquivo tem ' . crmMidiaTamanho(strlen($conteudo)) . ').');
    }
    if ($tipo === 'sticker' && $canal === 'whatsapp' && !crmMidiaFigurinhaValida($conteudo)) {
        return $falha('Figurinha do WhatsApp precisa ser WEBP de 512×512 (até 100 KB, ou 500 KB se animada). Use "Criar figurinha" para converter uma imagem.');
    }

    $legenda = crmLimparTexto($legenda, 1024);
    $nome = crmMidiaNomeSeguro($nomeOriginal, $mime);
    $legendaJunto = $canal === 'whatsapp' && in_array($tipo, ['image', 'video', 'document'], true);

    // Resposta citando: o arquivo leva a citação (no Messenger, que sobe o arquivo junto, ela fica só no CRM).
    $citada = crmMensagemCitada($pdo, $conversa, $respostaA);
    crmUsarContaDaConversa($conversa);
    if ($canal === 'whatsapp') {
        $resultado = metaWaEnviarArquivo($conversa['contato_externo'], $tipo, $conteudo, $mime, $nome, $legendaJunto ? $legenda : '', $citada['meta_id'] ?? null);
    } elseif ($canal === 'messenger') {
        $resultado = metaPaginaEnviarArquivo($conversa['contato_externo'], $tipo, $conteudo, $mime, $nome, $humanAgent);
    } else {
        $resultado = crmPaginaConfigurada() ? null : metaSimularEnvio();
        if ($resultado === null) {
            $url = crmMidiaPublicar($conteudo, $mime);
            $resultado = $url === null
                ? ['ok' => false, 'id' => null, 'erro' => 'Não foi possível preparar o link do arquivo para o Instagram (pasta crm-midia sem permissão).', 'simulado' => false, 'codigo' => null, 'http' => 0]
                : metaPaginaEnviarArquivoPorLink($conversa['contato_externo'], $tipo, $url, $humanAgent, $citada['meta_id'] ?? null);
        }
    }

    $mensagemId = crmInserirMensagem($pdo, $conversa, [
        'direcao' => 'saida',
        'tipo' => 'midia',
        'corpo' => $legendaJunto ? $legenda : '',
        'meta_id' => $resultado['ok'] && !$resultado['simulado'] ? $resultado['id'] : null,
        'status' => $resultado['ok'] ? ($resultado['simulado'] ? 'simulada' : 'enviada') : 'falhou',
        'erro' => $resultado['erro'],
        'midia_tipo' => $tipo,
        'midia_mime' => $mime,
        'midia_nome' => $tipo === 'document' ? $nome : null,
        'human_agent' => $humanAgent,
        'resposta_a_id' => $citada['id'] ?? null,
        'autor_id' => $autor['id'] ?? null,
        'autor_nome' => $autor['nome'] ?? null,
    ]);

    if (crmMidiaGarantirPasta(crmMidiaPasta())) {
        @file_put_contents(crmMidiaArquivoCache($mensagemId), $conteudo);
    }

    Logger::audit('crm_midia_enviada', [
        'conversa_id' => (int) $conversa['id'],
        'canal' => $canal,
        'tipo' => $tipo,
        'bytes' => strlen($conteudo),
        'ok' => $resultado['ok'],
        'simulado' => $resultado['simulado'],
    ]);

    // Messenger e Instagram não têm legenda: o texto sai logo depois, como mensagem.
    if ($resultado['ok'] && !$legendaJunto && $legenda !== '') {
        $conversaAtual = crmBuscarConversa($pdo, (int) $conversa['id']) ?? $conversa;
        $texto = crmEnviarTexto($pdo, $conversaAtual, $legenda, $autor);
        if (!$texto['ok']) {
            return ['ok' => true, 'erro' => 'O arquivo foi, mas o texto não: ' . $texto['erro'], 'mensagem_id' => $mensagemId];
        }
    }

    return ['ok' => $resultado['ok'], 'erro' => $resultado['erro'], 'mensagem_id' => $mensagemId];
}

function crmMidiaTamanho(int $bytes): string
{
    if ($bytes >= 1024 * 1024) {
        return str_replace('.', ',', (string) round($bytes / 1048576, 1)) . ' MB';
    }

    return max(1, (int) round($bytes / 1024)) . ' KB';
}

/** Figurinha do WhatsApp: WEBP 512×512; estática até 100 KB, animada até 500 KB. */
function crmMidiaFigurinhaValida(string $webp): bool
{
    if (substr($webp, 0, 4) !== 'RIFF' || substr($webp, 8, 4) !== 'WEBP') {
        return false;
    }
    $animada = str_contains(substr($webp, 0, 4096), 'ANIM');
    if (strlen($webp) > ($animada ? 500 : 100) * 1024) {
        return false;
    }
    $tamanho = crmWebpDimensoes($webp);

    return $tamanho !== null && $tamanho[0] === 512 && $tamanho[1] === 512;
}

/** Largura e altura de um WEBP (VP8, VP8L ou VP8X), sem precisar de GD. */
function crmWebpDimensoes(string $webp): ?array
{
    $bloco = substr($webp, 12, 4);
    if ($bloco === 'VP8X' && strlen($webp) >= 30) {
        $l = unpack('V', substr($webp, 24, 3) . "\0")[1] + 1;
        $a = unpack('V', substr($webp, 27, 3) . "\0")[1] + 1;

        return [$l, $a];
    }
    if ($bloco === 'VP8 ' && strlen($webp) >= 30) {
        $l = unpack('v', substr($webp, 26, 2))[1] & 0x3FFF;
        $a = unpack('v', substr($webp, 28, 2))[1] & 0x3FFF;

        return [$l, $a];
    }
    if ($bloco === 'VP8L' && strlen($webp) >= 25) {
        $bits = unpack('V', substr($webp, 21, 4))[1];

        return [($bits & 0x3FFF) + 1, (($bits >> 14) & 0x3FFF) + 1];
    }

    return null;
}
