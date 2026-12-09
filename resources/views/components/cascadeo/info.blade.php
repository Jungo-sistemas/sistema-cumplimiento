@props(['label' => 'Más información'])
{{--
    Botón circular "i" con una explicación: se ve al pasar el cursor y se queda fija con un clic
    (en el celular, al tocarlo). Va dentro de un título con la clase cs-label-info, que es la
    referencia para colocar la burbuja a todo su ancho.
--}}
<span class="cs-info" x-data="{ hover: false, pinned: false }"
      @mouseenter="hover = true" @mouseleave="hover = false"
      @click.outside="pinned = false" @keydown.escape.stop="pinned = false; hover = false">
    <button type="button" class="cs-info-btn" @click="pinned = ! pinned" :aria-expanded="hover || pinned" aria-label="{{ $label }}">i</button>
    <span class="cs-info-pop" x-show="hover || pinned" x-transition.opacity style="display:none" role="tooltip">{{ $slot }}</span>
</span>
