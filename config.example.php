<?php
// Modelo de config.php — copie este arquivo para config.php e preencha com os
// dados reais do banco (hPanel > Bancos de Dados > Gerenciar). O config.php real
// não é versionado (está no .gitignore) para não expor credenciais no GitHub.
// No servidor, ele deve ficar UM NÍVEL ACIMA da public_html (fora da pasta
// pública do site), pra sobreviver mesmo se a public_html for limpa e
// resubstituída por um novo upload.
$DB_HOST = 'localhost';
$DB_NAME = 'u654041352_Reserva';
$DB_USER = 'TROQUE_PELO_SEU_USUARIO';
$DB_PASS = 'TROQUE_PELA_SUA_SENHA';

// ── Endereços do site e do app do CRM (são dois sistemas separados, no mesmo banco) ──
$SITE_URL = '';            // ex.: 'https://seudominio.com.br' — o app do CRM usa para os links "Reservas" e "Clientes"
$CRM_APP_URL = '';         // ex.: 'https://crm.seudominio.com.br' — o site usa no item "CRM" do menu (vazio = pasta crm/)

// ── CRM (WhatsApp, Messenger e Instagram pela API oficial da Meta) ─────────────
// Deixe vazio enquanto não conectar: o CRM fica em "modo de teste" (nada sai para a Meta).
// Onde achar cada valor: README, seção "CRM". Nunca suba este arquivo para o GitHub.
$META_APP_SECRET = '';     // App da Meta > Configurações do app > Básico > Chave secreta do app
$META_VERIFY_TOKEN = '';   // Você inventa (ex.: 40 letras e números aleatórios) e repete no painel do webhook
$WA_PHONE_NUMBER_ID = '';  // WhatsApp > Configuração da API > Identificação do número de telefone
$WA_WABA_ID = '';          // WhatsApp > Configuração da API > Identificação da conta do WhatsApp Business
$WA_ACCESS_TOKEN = '';     // Token permanente de um Usuário do sistema (Gerenciador de Negócios)
$META_PAGE_ID = '';        // ID da Página do Facebook (Messenger)
$META_PAGE_TOKEN = '';     // Token de acesso da Página (permanente, gerado pelo Usuário do sistema)
$META_IG_ID = '';          // ID do Instagram profissional ligado à Página (o "Testar conexão" mostra)
$META_GRAPH_VERSION = 'v23.0';
// Segunda conta (opcional): outro número de WhatsApp, outra Página e/ou outro Instagram. Cada conversa
// responde pela conta que recebeu. Vazio = não usa. WA_WABA_ID_2 e WA_ACCESS_TOKEN_2 vazios usam os da
// conta 1 (dois números do mesmo negócio). O Instagram 2 precisa da Página 2 (responde pelo token dela).
$WA_PHONE_NUMBER_ID_2 = '';
$WA_WABA_ID_2 = '';
$WA_ACCESS_TOKEN_2 = '';
$META_PAGE_ID_2 = '';
$META_PAGE_TOKEN_2 = '';
$META_IG_ID_2 = '';
// Nomes que aparecem no CRM quando há duas contas no canal (vazio = "WhatsApp 1", "WhatsApp 2"...):
$WA_NOME = '';             // ex.: 'Pampulha'
$WA_NOME_2 = '';           // ex.: 'Casarão'
$META_PAGE_NOME = '';
$META_PAGE_NOME_2 = '';
$META_IG_NOME = '';
$META_IG_NOME_2 = '';
// Estimativa de custo (tabela da Meta para o Brasil, em dólar por mensagem):
$CRM_DOLAR = 5.40;
$CRM_IOF = 0.035;
$CRM_PRECO_UTILIDADE_USD = 0.0068;
$CRM_PRECO_MARKETING_USD = 0.0625;
$CRM_PRECO_AUTENTICACAO_USD = 0.0068;

// ── Respostas sugeridas por IA (opcional, paga por uso na Anthropic) ───────────
// Deixe vazio se não quiser usar sugestões por IA no CRM.
$ANTHROPIC_API_KEY = '';   // console.anthropic.com > API Keys
$CRM_IA_MODELO = '';       // vazio usa o padrão (claude-haiku-5-5)

try {
    $pdo = new PDO(
        "mysql:host={$DB_HOST};dbname={$DB_NAME};charset=utf8mb4",
        $DB_USER,
        $DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (PDOException $e) {
    if (class_exists('Logger')) {
        Logger::fatal('Falha ao conectar ao banco de dados', [
            'action' => 'db_connection_failed',
            'db_host' => $DB_HOST,
            'db_name' => $DB_NAME,
            'exception' => $e,
        ]);
    }
    http_response_code(500);
    die('Erro ao conectar ao banco de dados.');
}
