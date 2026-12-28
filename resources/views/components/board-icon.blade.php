@props(['name'])

<svg {{ $attributes->class('board-icon') }} aria-hidden="true"><use href="#icon-{{ $name }}"></use></svg>
