{{-- CRM-V5-22: one decorative V5 scene above the text that carries the meaning; motion-scenes.js draws it in the page's own brand. --}}
@props(['name' => 'empty'])
<div @class(['motion-scene', 'motion-empty-scene' => $name !== '403']) data-motion-scene="{{ $name }}" aria-hidden="true"></div>
