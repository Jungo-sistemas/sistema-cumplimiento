{{--
    Foto del árbol del resumen (fase 1, 27 nov 2026): se arma en el navegador, sin guardar nada.

      - Imagen (PNG): el árbol tal como se ve (ramas abiertas y cerradas), a tamaño real, con
        encabezado (periodo, filtro de zonas, fecha) y la leyenda de colores.
      - PDF por ramas: todo el árbol abierto, carta horizontal. Una rama que cabe legible va en
        una página; si no cabe, va una página con el nodo y su nivel inmediato ("su equipo: pág. N")
        y luego una página por cada hijo que tiene equipo, igual hacia abajo.

    Se clona el árbol fuera de pantalla (sin las directivas de Alpine) y html-to-image lo dibuja
    con el propio navegador (html2canvas bajaba el texto de Inter y desplazaba las sombras);
    jsPDF arma el PDF. Las librerías se cargan solo al exportar. Recibe $exportInfo
    (title, period, zones, file) y $legend (tono => etiqueta).
--}}
<style>
    /* En la foto, sin animación ni efecto de hover */
    .cs-export .cs-node, .cs-export .cs-node:hover { transition: none !important; transform: none !important; }
</style>
<script>
    window.csTreeExport = (() => {
        const LIBS = {
            htmlToImage: 'https://cdn.jsdelivr.net/npm/html-to-image@1.11.11/dist/html-to-image.js',
            jspdf: 'https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js',
        };
        const INFO   = @json($exportInfo);
        const LEGEND = @json($legend);
        const TONES  = { red: '#833435', gold: '#F6BB00', green: '#396B4B', 'green-2': '#244632', 'green-3': '#11261A', none: '#D4D4D8' };

        // Carta horizontal en mm; 96 px por pulgada = 3.7795 px por mm
        const PAGE = { w: 279.4, h: 215.9, margin: 10, head: 13, foot: 9 };
        const PX_PER_MM = 96 / 25.4;
        const BOX = { w: PAGE.w - 2 * PAGE.margin, h: PAGE.h - 2 * PAGE.margin - PAGE.head - PAGE.foot };
        // Una rama completa va en una página si se ve al menos a este tamaño (si no, se parte)
        const MIN_SCALE = 0.5;

        const loading = {};
        const load = (src) => loading[src] ??= new Promise((resolve, reject) => {
            const s = document.createElement('script');
            s.src = src;
            s.onload = resolve;
            s.onerror = () => { delete loading[src]; reject(new Error('No se pudo cargar la librería para exportar. Revisa tu conexión.')); };
            document.head.appendChild(s);
        });

        const kids = (li) => [...li.querySelectorAll(':scope > ul > li')];
        const label = (li, cls) => li.querySelector(`:scope > .cs-node .${cls}`)?.textContent.trim() ?? '';

        // Copia limpia de un nodo: sin Alpine (no se vuelve a inicializar), sin selección; opcional
        // todo abierto y sin los botones de abrir/cerrar
        function clean(li, { open = false, toggles = true } = {}) {
            const copy = li.cloneNode(true);
            for (const el of [copy, ...copy.querySelectorAll('*')]) {
                for (const attr of [...el.attributes]) {
                    if (/^(x-|@|:)/.test(attr.name)) el.removeAttribute(attr.name);
                }
            }
            copy.querySelectorAll('.is-selected').forEach((el) => el.classList.remove('is-selected'));
            if (open) copy.querySelectorAll('ul').forEach((ul) => ul.style.removeProperty('display'));
            if (! toggles) copy.querySelectorAll('.cs-node-toggle').forEach((el) => el.remove());

            return copy;
        }

        // Escenario fuera de pantalla con los estilos del árbol (.cs > .cs-tree-bg > .cs-tree > ul)
        function stage(lis, headerHtml = '') {
            const root = document.createElement('div');
            root.className = 'cs cs-export';
            root.style.cssText = 'position:absolute;left:-100000px;top:0;width:max-content;background:#fff;padding:' + (headerHtml ? '24px' : '0');
            // Fuera del contenedor de la página no hereda su letra: se copia la del resumen
            root.style.fontFamily = getComputedStyle(document.querySelector('.cs') ?? document.body).fontFamily;
            root.innerHTML = headerHtml + '<div class="cs-tree-bg"><div class="cs-tree" style="overflow:visible"><ul></ul></div></div>';
            root.querySelector('ul').append(...lis);
            document.body.appendChild(root);

            return root;
        }

        function measure(li) {
            const root = stage([li]);
            const size = { w: root.scrollWidth, h: root.scrollHeight };
            root.remove();

            return size;
        }

        // Letra de la página (Inter, de Google Fonts) incrustada en la imagen. html-to-image no puede
        // leer esa hoja (es de otro dominio): se baja aquí, solo el archivo latino normal, y se pasa
        // como data URL. Si falla, la imagen usa la letra del sistema. Una vez por página.
        let fontCss = null;

        const asDataUrl = (blob) => new Promise((resolve) => {
            const reader = new FileReader();
            reader.onload = () => resolve(reader.result);
            reader.readAsDataURL(blob);
        });

        async function embedFont() {
            const link = [...document.querySelectorAll('link[rel="stylesheet"]')].find((l) => l.href.includes('fonts.googleapis.com'));
            if (! link) return '';
            const css = await (await fetch(link.href)).text();
            const faces = (css.match(/@font-face\s*{[^}]*}/g) ?? [])
                .filter((face) => /font-style:\s*normal/.test(face) && /U\+0000-00FF/i.test(face));
            const out = [];
            for (const face of faces) {
                const url = face.match(/url\(\s*['"]?([^'")]+)['"]?\s*\)/)?.[1];
                if (url) out.push(face.replace(url, await asDataUrl(await (await fetch(url)).blob())));
            }

            return out.join('\n');
        }

        async function draw(root) {
            const w = root.scrollWidth, h = root.scrollHeight;
            // El canvas tiene límite de tamaño: el árbol muy ancho se dibuja a menos resolución
            const pixelRatio = Math.max(0.5, Math.min(2, 14000 / w, 14000 / h));
            fontCss ??= await embedFont().catch(() => '');

            return window.htmlToImage.toCanvas(root, {
                backgroundColor: '#ffffff', pixelRatio, width: w, height: h, fontEmbedCSS: fontCss,
                // En la copia que se dibuja el escenario va en el origen, no fuera de pantalla
                style: { position: 'static', left: '0', top: '0' },
            });
        }

        const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
        const stamp = () => new Date().toLocaleString('es-MX', { dateStyle: 'short', timeStyle: 'short' });

        function header() {
            const legend = Object.entries(LEGEND).map(([tone, text]) =>
                `<span style="display:inline-block;margin-right:14px;line-height:1.5"><span style="display:inline-block;width:10px;height:10px;border-radius:50%;margin-right:6px;vertical-align:-1px;background:${TONES[tone]}"></span>${esc(text)}</span>`).join('');

            return `<div style="margin-bottom:14px">
                <div style="font-size:22px;font-weight:600;color:var(--cs-purple)">${esc(INFO.title)}</div>
                <div style="font-size:14px;color:var(--cs-muted);margin-top:2px">${esc(INFO.period)}${INFO.zones ? ' · ' + esc(INFO.zones) : ''} · Generado el ${esc(stamp())}</div>
                <div style="font-size:12px;color:var(--cs-muted);margin-top:8px">${legend}</div>
            </div>`;
        }

        function save(blob, name) {
            const url = URL.createObjectURL(blob);
            const a = Object.assign(document.createElement('a'), { href: url, download: name });
            document.body.appendChild(a);
            a.click();
            a.remove();
            setTimeout(() => URL.revokeObjectURL(url), 10000);
        }

        /** Imagen del árbol tal como se ve. */
        async function png(treeUl, progress = () => {}) {
            progress('Preparando imagen…');
            await load(LIBS.htmlToImage);
            const root = stage([...treeUl.children].map((li) => clean(li)), header());
            try {
                const canvas = await draw(root);
                const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/png'));
                save(blob, `${INFO.file}.png`);
            } finally {
                root.remove();
            }
        }

        // Páginas del PDF: la rama completa si cabe legible; si no, el nodo con su nivel inmediato
        // y luego cada hijo con equipo (recursivo)
        function plan(li, pages = []) {
            const size = measure(clean(li, { open: true, toggles: false }));
            const fits = Math.min(BOX.w * PX_PER_MM / size.w, BOX.h * PX_PER_MM / size.h) >= MIN_SCALE;
            if (fits || kids(li).length === 0) {
                pages.push({ li, full: true });
                return pages;
            }
            pages.push({ li, full: false });
            kids(li).filter((child) => kids(child).length > 0).forEach((child) => plan(child, pages));

            return pages;
        }

        // Nodo con solo su nivel inmediato; en cada hijo con equipo, a qué página ir
        function shallow(li, pageOf) {
            const copy = clean(li, { open: true, toggles: false });
            const originals = kids(li);
            [...copy.querySelectorAll(':scope > ul > li')].forEach((child, i) => {
                const sub = child.querySelector(':scope > ul');
                if (! sub) return;
                const count = sub.querySelectorAll(':scope > li').length;
                sub.remove();
                const ref = document.createElement('span');
                ref.className = 'cs-node-toggle';
                ref.textContent = `Su equipo (${count}): pág. ${pageOf.get(originals[i])}`;
                child.appendChild(ref);
            });

            return copy;
        }

        /** PDF por ramas, con todo el árbol abierto. */
        async function pdf(treeUl, progress = () => {}) {
            progress('Preparando PDF…');
            await Promise.all([load(LIBS.htmlToImage), load(LIBS.jspdf)]);

            const pages = [];
            [...treeUl.children].forEach((li) => plan(li, pages));
            const pageOf = new Map();
            pages.forEach((p, i) => { if (! pageOf.has(p.li)) pageOf.set(p.li, i + 1); });

            const doc = new window.jspdf.jsPDF({ orientation: 'landscape', unit: 'mm', format: 'letter' });
            const when = stamp();

            for (const [i, page] of pages.entries()) {
                progress(`Página ${i + 1} de ${pages.length}…`);
                const root = stage([page.full ? clean(page.li, { open: true, toggles: false }) : shallow(page.li, pageOf)]);
                // Tamaño real (px) antes de quitar el escenario
                const natural = { w: root.scrollWidth / PX_PER_MM, h: root.scrollHeight / PX_PER_MM };
                let canvas;
                try {
                    canvas = await draw(root);
                } finally {
                    root.remove();
                }
                if (i > 0) doc.addPage();

                // Encabezado: título, periodo y rama; número de página
                doc.setFont('helvetica', 'bold').setFontSize(13).setTextColor(39, 0, 82);
                doc.text(INFO.title, PAGE.margin, PAGE.margin + 5);
                doc.setFont('helvetica', 'normal').setFontSize(9).setTextColor(109, 109, 109);
                const branch = `${label(page.li, 'cs-node-level')} · ${label(page.li, 'cs-node-name')}${page.full ? '' : ' (nivel inmediato)'}`;
                doc.text(`${INFO.period}${INFO.zones ? ' · ' + INFO.zones : ''} · ${branch}`, PAGE.margin, PAGE.margin + 10, { maxWidth: BOX.w - 25 });
                doc.text(`Pág. ${i + 1} de ${pages.length}`, PAGE.w - PAGE.margin, PAGE.margin + 5, { align: 'right' });

                // El árbol, centrado en la caja; nunca más grande que su tamaño real
                const k =Math.min(1, BOX.w / natural.w, BOX.h / natural.h);
                const w = natural.w * k, h = natural.h * k;
                const x = PAGE.margin + (BOX.w - w) / 2;
                const y = PAGE.margin + PAGE.head;
                doc.addImage(canvas.toDataURL('image/png'), 'PNG', x, y, w, h, undefined, 'FAST');

                // Pie: leyenda y fecha
                let lx = PAGE.margin;
                const ly = PAGE.h - PAGE.margin - 2;
                doc.setFontSize(8);
                for (const [tone, text] of Object.entries(LEGEND)) {
                    const [r, g, b] = TONES[tone].match(/\w\w/g).map((hex) => parseInt(hex, 16));
                    doc.setFillColor(r, g, b).circle(lx + 1.4, ly - 1.1, 1.4, 'F');
                    doc.setTextColor(109, 109, 109).text(text, lx + 4, ly);
                    lx += 6 + doc.getTextWidth(text) + 4;
                }
                doc.text(`Generado el ${when}`, PAGE.w - PAGE.margin, ly, { align: 'right' });
            }

            doc.save(`${INFO.file}.pdf`);
        }

        return { png, pdf };
    })();
</script>
