/**
 * Mermaid diagrams in markdown artifacts (#49).
 *
 * The server renders a ```mermaid fence as an ordinary, sanitized code block. This turns
 * each of those blocks on the stage into the drawn diagram, in the browser.
 *
 * - Mermaid is a separate chunk, imported only once a diagram is found. A page without
 *   one downloads none of it.
 * - `securityLevel: 'strict'` keeps a diagram to a drawing: no click handlers, no raw
 *   HTML in labels. The source went through the markdown sanitizer as text, so Mermaid
 *   is the only thing that ever interprets it.
 * - A block that will not draw goes back to being a code block, with one line saying so.
 *
 * The code block is replaced rather than hidden, so its source text is not in the stage
 * for the comment anchors to find. The source is remembered per figure for a redraw.
 *
 * What the rest of the page may rely on:
 *   figure[data-diagram]        a diagram, `pending` or `drawn`; not an Anchor target
 *   pre[data-diagram-failed]    a block that would not draw, shown as code again
 *   html[data-diagrams=ready]   the newest pass has drawn, or given up on, every block
 *   `diagrams-drawn` on window  raised at that same moment, because the article's
 *                               height changed and the feedback rail must be placed again
 */

const SOURCE_SELECTOR = '[data-artifact-stage] pre > code.language-mermaid';
const FIGURE_SELECTOR = '[data-artifact-stage] figure[data-diagram]';

let mermaidModule = null;

/** The source text of each claimed figure, for a redraw and for a block that fails. */
const diagramSources = new WeakMap();

/**
 * Counts drawing passes. A pass that is no longer the newest (the appearance changed
 * again while it was drawing) leaves the page to the pass that replaced it.
 */
let drawPassCount = 0;

function darkAppearance() {
    return document.documentElement.classList.contains('dark');
}

function loadMermaid() {
    mermaidModule ??= import('mermaid').then((module) => module.default);

    return mermaidModule;
}

function drawFailureMessage() {
    return document.querySelector('[data-artifact-stage]')?.dataset.diagramError ?? '';
}

/**
 * Swap each untouched code block for an empty figure that remembers its source.
 */
function claimBlocks() {
    document.querySelectorAll(SOURCE_SELECTOR).forEach((code) => {
        const pre = code.parentElement;

        if (pre.dataset.diagramFailed !== undefined) {
            return;
        }

        const figure = document.createElement('figure');
        figure.className = 'atelier-diagram';
        figure.dataset.diagram = 'pending';
        diagramSources.set(figure, code.textContent);
        pre.replaceWith(figure);
    });
}

/**
 * Put the source back as the code block it was, marked so it is not claimed again.
 */
function restoreAsCodeBlock(figure) {
    const pre = document.createElement('pre');
    pre.dataset.diagramFailed = '';

    const code = document.createElement('code');
    code.className = 'language-mermaid';
    code.textContent = diagramSources.get(figure) ?? '';
    pre.appendChild(code);

    // A div, not a paragraph: the comment gutter pins paragraphs, and this is not content.
    const note = document.createElement('div');
    note.className = 'atelier-diagram-error';
    note.setAttribute('role', 'note');
    note.textContent = drawFailureMessage();

    figure.replaceWith(pre, note);
}

async function draw(mermaid, figure, theme, pass, index) {
    const source = diagramSources.get(figure) ?? '';

    try {
        if ((await mermaid.parse(source, { suppressErrors: true })) === false) {
            throw new Error('invalid diagram');
        }

        // The id prefixes every id inside the SVG, so each drawing needs one of its own.
        const { svg } = await mermaid.render(`atelier-diagram-${pass}-${index}`, source, {
            config: { theme },
        });

        if (pass !== drawPassCount) {
            return;
        }

        figure.innerHTML = svg;
        figure.dataset.diagram = 'drawn';
    } catch (error) {
        if (pass === drawPassCount && figure.isConnected) {
            restoreAsCodeBlock(figure);
        }
    }
}

/**
 * Tell the page the newest pass is finished: the article has its final height.
 */
function announceDrawn() {
    document.documentElement.dataset.diagrams = 'ready';
    window.dispatchEvent(new CustomEvent('diagrams-drawn'));
}

async function drawAll() {
    claimBlocks();

    const figures = [...document.querySelectorAll(FIGURE_SELECTOR)];

    if (! figures.length) {
        return;
    }

    const pass = (drawPassCount += 1);
    const theme = darkAppearance() ? 'dark' : 'default';

    let mermaid;

    try {
        mermaid = await loadMermaid();
        mermaid.initialize({ startOnLoad: false, securityLevel: 'strict' });
    } catch (error) {
        mermaidModule = null;

        if (pass === drawPassCount) {
            figures.forEach(restoreAsCodeBlock);
            announceDrawn();
        }

        return;
    }

    await Promise.all(figures.map((figure, index) => draw(mermaid, figure, theme, pass, index)));

    if (pass === drawPassCount) {
        announceDrawn();
    }
}

function boot() {
    drawAll();

    // The appearance is a class on <html>; a diagram's colours are baked into its SVG.
    let dark = darkAppearance();

    new MutationObserver(() => {
        if (darkAppearance() !== dark) {
            dark = darkAppearance();
            drawAll();
        }
    }).observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
} else {
    boot();
}
