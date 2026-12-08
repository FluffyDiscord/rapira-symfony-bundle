<?php

namespace FluffyDiscord\RapiraBundle\Tests\Fixture;

class ExtraParameterEchoService
{
    public function echo(EchoRequest $request, string $prefix): EchoReply
    {
        return new EchoReply(['text' => $prefix . $request->getText()]);
    }
}
