<?php

declare(strict_types=1);

namespace Suawave\Payment\Core;

interface HttpTransportInterface
{
    public function get(string $url): HttpResponse;
}
