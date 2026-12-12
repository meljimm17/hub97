@props(['disabled' => false, 'invalid' => false])

@php
    $modelField = $attributes->wire('model')->value() ?: $attributes->get('name');
    $hasError = $invalid || ($modelField && isset($errors) && $errors->has($modelField));
    $borderClasses = $hasError
        ? 'border-red-500 bg-red-50/40 focus:border-red-500 focus:ring-red-500'
        : 'border-sage bg-white focus:border-pine focus:ring-pine';
@endphp

<input @disabled($disabled) {{ $attributes->merge(['class' => "rounded-lg {$borderClasses} text-charcoal placeholder:text-charcoal/40 disabled:bg-surface"]) }}>
