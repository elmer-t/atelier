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
 * for the comment anchors to find. The source is kept on the figure for a redraw.
 */

const SOURCE_SELECTOR = '[data-artifact-stage] pre > code.language-mermaid';
const FIGURE_SELECTOR = '[data-artifact-stage] figure[data-diagram]';

let mermaidModule = null;

/** Counts renders, so every SVG gets ids of its own and a stale redraw can be dropped. */
let serial = 0;

function darkAppearance() {
    return document.documentElement.classList.contains('dark');
}

function loadMermaid() {
    mermaidModule ??= import('mermaid').then((module) => module.default);

    return mermaidModule;
}

function message() {
    return document.querySelector('[data-artifact-stage]')?.dataset.diagramError
        || 'This diagram could not be drawn.';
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
        figure.diagramSource = code.textContent;
        pre.replaceWith(figure);
    });
}

/**
 * Put the source back as the code block it was, marked so it is not claimed again.
 */
function fail(figure) {
    const pre = document.createElement('pre');
    pre.dataset.diagramFailed = '';

    const code = document.createElement('code');
    code.className = 'language-mermaid';
    code.textContent = figure.diagramSource;
    pre.appendChild(code);

    // A div, not a paragraph: the comment gutter pins paragraphs, and this is not content.
    const note = document.createElement('div');
    note.className = 'atelier-diagram-error';
    note.setAttribute('role', 'note');
    note.textContent = message();

    figure.replaceWith(pre, note);
}

async function draw(mermaid, figure, theme, run) {
    const source = figure.diagramSource;

    try {
        if ((await mermaid.parse(source, { suppressErrors: true })) === false) {
            throw new Error('invalid diagram');
        }

        const { svg } = await mermaid.render(`atelier-diagram-${run}-${(serial += 1)}`, source, {
            config: { securityLevel: 'strict', theme },
        });

        // A newer redraw (the appearance changed again) owns the figure now.
        if (figure.dataset.diagramRun !== String(run)) {
            return;
        }

        figure.innerHTML = svg;
        figure.dataset.diagram = 'drawn';
    } catch (error) {
        if (figure.isConnected) {
            fail(figure);
        }
    }
}

let runs = 0;

async function drawAll() {
    claimBlocks();

    const figures = [...document.querySelectorAll(FIGURE_SELECTOR)];

    if (! figures.length) {
        return;
    }

    const run = (runs += 1);
    const theme = darkAppearance() ? 'dark' : 'default';

    figures.forEach((figure) => {
        figure.dataset.diagramRun = String(run);
    });

    let mermaid;

    try {
        mermaid = await loadMermaid();
        mermaid.initialize({ startOnLoad: false, securityLevel: 'strict' });
    } catch (error) {
        mermaidModule = null;
        figures.forEach(fail);

        return;
    }

    await Promise.all(figures.map((figure) => draw(mermaid, figure, theme, run)));

    document.documentElement.dataset.diagrams = 'ready';

    // A drawn diagram is not as tall as its source was, and the feedback rail places every
    // Thread level with text that just moved. The rail redraws its anchors on this event.
    window.dispatchEvent(new CustomEvent('diagrams-drawn'));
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
