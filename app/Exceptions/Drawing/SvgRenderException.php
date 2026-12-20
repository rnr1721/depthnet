<?php

namespace App\Exceptions\Drawing;

/**
 * An SVG was refused (unsafe, too big, not SVG) or could not be rendered.
 * The message is meant for the agent: short and actionable.
 */
class SvgRenderException extends \RuntimeException
{
}
