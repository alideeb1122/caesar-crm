@props(['name'])
@php($icons = ['departments' => 'sitemap', 'employees' => 'users', 'sessions' => 'devices', 'add' => 'plus', 'success' => 'circle-check', 'pending' => 'clock'])
<i {{ $attributes->class(['ti', 'tabler-'.($icons[$name] ?? 'alert-circle')]) }} aria-hidden="true"></i>
