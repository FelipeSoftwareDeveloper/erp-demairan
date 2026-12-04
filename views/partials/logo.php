<?php
/**
 * Demairan symbol (the Mairan cycle): mimosa arc, inner clock and the dawn dot.
 * $negative = true for dark backgrounds (white inner circle); otherwise midnight.
 */
$inner = !empty($negative) ? '#F3F5F8' : '#0F1B2D';
?><svg class="brand-mark" viewBox="44 68 152 152" aria-hidden="true" focusable="false"><path d="M120 80 A64 64 0 1 1 56 144" fill="none" stroke="#22C39A" stroke-width="16" stroke-linecap="round"/><circle cx="120" cy="144" r="24" fill="<?= $inner ?>"/><circle cx="72" cy="96" r="12" fill="#F5A524"/></svg>
