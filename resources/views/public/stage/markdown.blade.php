<article class="mx-auto max-w-3xl px-6 py-12">
    {{-- data-artifact-stage marks the region comment anchors are resolved against. --}}
    {{-- A ```mermaid block arrives as a code block and is drawn in the browser (#49);
         the message is for one that will not draw. --}}
    <div class="atelier-prose" data-artifact-stage data-diagram-error="{{ __('This diagram could not be drawn. Its source is shown instead.') }}">
        {!! $renderedBody !!}
    </div>
</article>
