/*
 * Markdown simples para as respostas dos modelos nas Conversas (backoffice).
 * Seguro por construção: o texto é todo escapado ANTES de ser formatado, por isso nada do que o modelo escreve
 * vira HTML ou script; só os links http(s) passam a <a>. Aguenta texto a meio (resposta ao vivo): um bloco de
 * código ainda sem ``` de fecho aparece já como código.
 * Suporta: títulos, negrito, itálico, riscado, código (em linha e em bloco), listas (também encaixadas),
 * citações, tabelas, linhas horizontais e links.
 */
(() => {
    const esc = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

    // Recebe texto JÁ escapado.
    const inline = (s) => {
        const codes = [];
        s = s.replace(/`([^`\n]+)`/g, (_, c) => { codes.push(c); return '\u0000' + (codes.length - 1) + '\u0000'; });
        s = s.replace(/\[([^\]\n]+)\]\((https?:\/\/[^\s)]+)\)/g, '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>');
        s = s.replace(/(^|[\s(])(https?:\/\/[^\s<)]+[^\s<).,;:!?])/g, '$1<a href="$2" target="_blank" rel="noopener noreferrer">$2</a>');
        s = s.replace(/\*\*([^*\n]+?)\*\*/g, '<strong>$1</strong>').replace(/__([^_\n]+?)__/g, '<strong>$1</strong>');
        s = s.replace(/(^|[^*\w])\*(?!\s)([^*\n]+?)\*(?!\w)/g, '$1<em>$2</em>');
        s = s.replace(/(^|[^_\w])_(?!\s)([^_\n]+?)_(?!\w)/g, '$1<em>$2</em>');
        s = s.replace(/~~([^~\n]+)~~/g, '<del>$1</del>');
        return s.replace(/\u0000(\d+)\u0000/g, (_, i) => '<code>' + codes[i] + '</code>');
    };
    const fmt = (s) => inline(esc(s));

    const LIST = /^(\s*)([-*+]|\d+[.)])\s+/;
    const cells = (l) => l.trim().replace(/^\|/, '').replace(/\|$/, '').split('|').map((c) => c.trim());

    const renderList = (items) => {
        let html = '';
        const stack = [];
        for (const it of items) {
            while (stack.length && it.indent < stack[stack.length - 1].indent) {
                html += '</li></' + stack.pop().tag + '>';
            }
            if (!stack.length || it.indent > stack[stack.length - 1].indent) {
                const tag = it.ordered ? 'ol' : 'ul';
                stack.push({ indent: it.indent, tag });
                html += '<' + tag + (it.ordered && it.start !== 1 && stack.length === 1 ? ' start="' + it.start + '"' : '') + '><li>';
            } else {
                html += '</li><li>';
            }
            html += fmt(it.text).replace(/\n/g, '<br>');
        }
        while (stack.length) html += '</li></' + stack.pop().tag + '>';
        return html;
    };

    const render = (src) => {
        const lines = src.replace(/\r\n?/g, '\n').split('\n');
        const out = [];
        let i = 0;
        while (i < lines.length) {
            const line = lines[i];
            let m;
            if (/^\s*```/.test(line)) { // bloco de código
                const lang = line.trim().slice(3).trim();
                const body = [];
                i++;
                while (i < lines.length && !/^\s*```\s*$/.test(lines[i])) body.push(lines[i++]);
                i++;
                out.push('<pre><code' + (lang ? ' data-lang="' + esc(lang) + '"' : '') + '>' + esc(body.join('\n')) + '</code></pre>');
            } else if (!line.trim()) {
                i++;
            } else if ((m = line.match(/^\s*(#{1,6})\s+(.*?)\s*#*\s*$/))) {
                const level = Math.min(6, m[1].length + 2); // # → h3: os títulos não competem com os da página
                out.push('<h' + level + '>' + fmt(m[2]) + '</h' + level + '>');
                i++;
            } else if (/^\s*([-*_])(\s*\1){2,}\s*$/.test(line)) {
                out.push('<hr>');
                i++;
            } else if (line.includes('|') && i + 1 < lines.length && /^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)*\|?\s*$/.test(lines[i + 1])) {
                const head = cells(line);
                const align = cells(lines[i + 1]).map((c) => (c.endsWith(':') ? (c.startsWith(':') ? 'center' : 'right') : ''));
                const td = (tag, c, k) => '<' + tag + (align[k] ? ' style="text-align:' + align[k] + '"' : '') + '>' + fmt(c) + '</' + tag + '>';
                let html = '<div class="md-table"><table><thead><tr>' + head.map((c, k) => td('th', c, k)).join('') + '</tr></thead><tbody>';
                i += 2;
                while (i < lines.length && lines[i].includes('|') && lines[i].trim()) {
                    html += '<tr>' + cells(lines[i++]).map((c, k) => td('td', c, k)).join('') + '</tr>';
                }
                out.push(html + '</tbody></table></div>');
            } else if (/^\s*>/.test(line)) {
                const body = [];
                while (i < lines.length && /^\s*>/.test(lines[i])) body.push(lines[i++].replace(/^\s*>\s?/, ''));
                out.push('<blockquote>' + render(body.join('\n')) + '</blockquote>');
            } else if (LIST.test(line)) {
                const items = [];
                while (i < lines.length) {
                    if ((m = lines[i].match(LIST))) {
                        const n = parseInt(m[2], 10);
                        items.push({ indent: m[1].replace(/\t/g, '    ').length, ordered: !isNaN(n), start: n, text: lines[i].slice(m[0].length) });
                        i++;
                    } else if (items.length && /^\s{2,}\S/.test(lines[i])) {
                        items[items.length - 1].text += '\n' + lines[i++].trim(); // continuação do item
                    } else if (!lines[i].trim() && i + 1 < lines.length && LIST.test(lines[i + 1])) {
                        i++; // linha em branco entre itens da mesma lista
                    } else {
                        break;
                    }
                }
                out.push(renderList(items));
            } else {
                const para = [];
                while (i < lines.length && lines[i].trim() && !/^\s*(```|#{1,6}\s|>)/.test(lines[i]) && !LIST.test(lines[i])
                       && !(lines[i].includes('|') && i + 1 < lines.length && /^\s*\|?\s*:?-{2,}/.test(lines[i + 1]))) {
                    para.push(fmt(lines[i++]));
                }
                if (!para.length) para.push(fmt(lines[i++]));
                out.push('<p>' + para.join('<br>') + '</p>');
            }
        }
        return out.join('\n');
    };

    window.chatMarkdown = render;

    // Mensagens já guardadas: o servidor manda o texto escapado; aqui passa a formatado.
    document.querySelectorAll('[data-md]').forEach((el) => {
        el.innerHTML = render(el.textContent);
        el.classList.add('chat-md');
    });
})();
