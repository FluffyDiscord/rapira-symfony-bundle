<?php

namespace FluffyDiscord\RapiraBundle\ErrorHandler;

use Symfony\Component\ErrorHandler\ErrorRenderer\HtmlErrorRenderer;

final class DebugErrorPage
{
    public static function render(\Throwable $throwable): string
    {
        $renderer = new HtmlErrorRenderer(true);

        return $renderer->render($throwable)->getAsString();
    }
}
