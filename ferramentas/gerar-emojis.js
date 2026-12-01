// Gera crm-emojis-dados.js (lista de emojis do seletor do CRM) a partir dos arquivos oficiais do Unicode/CLDR.
// Não roda no servidor: só no computador, quando sair versão nova dos emojis.
//
// Uso:
//   curl -o emoji-test.txt https://www.unicode.org/Public/emoji/latest/emoji-test.txt
//   curl -o pt.json  https://raw.githubusercontent.com/unicode-org/cldr-json/main/cldr-json/cldr-annotations-full/annotations/pt/annotations.json
//   curl -o ptd.json https://raw.githubusercontent.com/unicode-org/cldr-json/main/cldr-json/cldr-annotations-derived-full/annotationsDerived/pt/annotations.json
//   node ferramentas/gerar-emojis.js emoji-test.txt pt.json ptd.json 17.0 > crm-emojis-dados.js
//
// O último argumento é a versão máxima incluída: emoji muito novo ainda não aparece no celular da maioria
// dos clientes (nem na fonte de emojis), então fica de fora até os aparelhos alcançarem.
'use strict';

const fs = require('fs');
const [arquivoTeste, arquivoPt, arquivoPtDerivado, versaoMaxima = '17.0'] = process.argv.slice(2);
if (!arquivoTeste || !arquivoPt || !arquivoPtDerivado) {
    console.error('Uso: node gerar-emojis.js emoji-test.txt pt.json ptd.json [versão máxima]');
    process.exit(1);
}

const nomesPt = Object.assign(
    {},
    JSON.parse(fs.readFileSync(arquivoPtDerivado, 'utf8')).annotationsDerived.annotations,
    JSON.parse(fs.readFileSync(arquivoPt, 'utf8')).annotations.annotations
);

// Grupos do Unicode → abas do seletor (Smileys e Pessoas juntos, como no WhatsApp).
const ABAS = {
    'Smileys & Emotion': 0, 'People & Body': 0, 'Animals & Nature': 1, 'Food & Drink': 2,
    'Activities': 3, 'Travel & Places': 4, 'Objects': 5, 'Symbols': 6, 'Flags': 7,
};
const TONS = ['\u{1F3FB}', '\u{1F3FC}', '\u{1F3FD}', '\u{1F3FE}', '\u{1F3FF}'];
const REGEX_TOM = /(:|,)?\s*(light|medium-light|medium|medium-dark|dark) skin tone/g;

function semAcento(texto) {
    return texto.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
}

function nomePt(emoji) {
    return nomesPt[emoji] || nomesPt[emoji.replace(/\uFE0F/g, '')] || null;
}

// Palavras do dia a dia da churrascaria que o CLDR não traz (a busca e o ":nome" acham por elas também).
const EXTRAS = {
    '👍': 'joinha|blz|positivo|fechado|combinado',
    '🙏': 'obrigado|obrigada|por favor|amem|grato|grata',
    '😂': 'kkkk|rindo muito|hahaha',
    '❤\uFE0F': 'coracao|amei|te amo',
    '😍': 'amei|apaixonado|lindo',
    '🥰': 'amei|carinho|fofo',
    '😋': 'delicia|gostoso|saboroso|hmm',
    '🤤': 'delicia|com fome|agua na boca',
    '👏': 'parabens|aplausos|palmas',
    '🎉': 'parabens|festa|comemoracao|aniversario',
    '🥳': 'parabens|festa|aniversario|comemoracao',
    '🎂': 'aniversario|parabens|bolo',
    '🎁': 'presente|cortesia|brinde|aniversario',
    '🍖': 'picanha|costela|espeto|rodizio',
    '🥩': 'picanha|churrasco|rodizio|bife',
    '🔥': 'brasa|churrasco|fogo|top',
    '🍻': 'cerveja|chopp|chope|brinde',
    '🍺': 'cerveja|chopp|chope',
    '🍷': 'vinho|taca',
    '🥗': 'salada|buffet',
    '🍽\uFE0F': 'mesa|almoco|jantar|restaurante|reserva',
    '📅': 'reserva|data|agenda|dia',
    '🕗': 'horario|hora',
    '⏰': 'horario|hora|lembrete',
    '📍': 'endereco|localizacao|onde fica|mapa',
    '🚗': 'estacionamento|carro|manobrista',
    '👋': 'bom dia|boa tarde|boa noite|oi|ola',
    '😉': 'piscadinha',
    '✅': 'confirmado|ok|certo|feito',
    '❌': 'cancelado|nao|errado',
    '💳': 'cartao|pagamento|credito|debito',
    '💰': 'dinheiro|valor|preco|pix',
    '👨\u200D👩\u200D👧\u200D👦': 'familia|criancas',
    '👶': 'bebe|crianca|cadeirinha',
};

const abas = [[], [], [], [], [], [], [], []];
const porNome = new Map(); // nome em inglês do emoji base → item
let grupo = '';

for (const linha of fs.readFileSync(arquivoTeste, 'utf8').split(/\r?\n/)) {
    const g = linha.match(/^# group: (.+)$/);
    if (g) {
        grupo = g[1].trim();
        continue;
    }
    const m = linha.match(/^[0-9A-F ]+;\s*fully-qualified\s*#\s*(\S+)\s+E(\d+\.\d+)\s+(.+)$/);
    if (!m || !(grupo in ABAS)) {
        continue;
    }
    const [, emoji, versao, nomeIngles] = m;
    if (parseFloat(versao) > parseFloat(versaoMaxima)) {
        continue;
    }

    const tons = TONS.filter((tom) => emoji.includes(tom));
    if (tons.length > 0) {
        // Variação de tom de pele: só entram as de tom único (o seletor tem um tom para todos os emojis).
        const base = porNome.get(nomeIngles.replace(REGEX_TOM, '').replace(/:\s*$/, '').trim());
        const unico = new Set(tons).size === 1 && [...emoji].filter((c) => TONS.includes(c)).length >= 1;
        const todosIguais = [...emoji].filter((c) => TONS.includes(c)).every((c) => c === tons[0]);
        if (base && unico && todosIguais) {
            base.tons = base.tons || ['', '', '', '', ''];
            base.tons[TONS.indexOf(tons[0])] = emoji;
        }
        continue;
    }

    const pt = nomePt(emoji);
    const nome = pt && pt.tts ? pt.tts[0] : nomeIngles;
    const extras = (EXTRAS[emoji] || EXTRAS[emoji.replace(/\uFE0F/g, '')] || '').split('|').filter(Boolean);
    const palavras = new Set([nome, ...(pt && pt.default ? pt.default : []), ...extras, nomeIngles].map(semAcento));
    const item = { e: emoji, n: nome, b: [...palavras].join('|') };
    porNome.set(nomeIngles, item);
    abas[ABAS[grupo]].push(item);
}

// Formato compacto: cada aba é uma string; itens separados por \n, campos por \t:
// emoji \t nome \t palavras de busca \t (5 variações de tom separadas por espaço, quando existem).
const saida = abas.map((itens) => itens.map((item) => {
    const campos = [item.e, item.n, item.b];
    if (item.tons && item.tons.every(Boolean)) {
        campos.push(item.tons.join(' '));
    }
    return campos.join('\t');
}).join('\n'));

const total = abas.reduce((soma, itens) => soma + itens.length, 0);
process.stdout.write(
    '// Gerado por ferramentas/gerar-emojis.js (Unicode Emoji até ' + versaoMaxima + ', nomes em português do CLDR).\n'
    + '// ' + total + ' emojis. Não edite à mão: rode o gerador de novo.\n'
    + 'window.CrmEmojisDados = ' + JSON.stringify(saida) + ';\n'
);
