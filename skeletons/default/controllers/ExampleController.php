<?php

declare(strict_types=1);

namespace App;

use Mammu\Http\ControllerBase;
use Mammu\Http\Http;
use Mammu\Http\Response;
use Mammu\Http\Router;

class ExampleController extends ControllerBase {
    #[Router(path: 'runtime', method: 'GET', version: 1)]
    public function inspect(): Response {
        return Http::response('ok', [
            'method' => $this->method,
            'data' => $this->data,
        ]);
    }

    #[Router(path: 'runtime', method: 'POST', version: 1)]
    public function submit(): Response {
        return $this->inspect();
    }
}
