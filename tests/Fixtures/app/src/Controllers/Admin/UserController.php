<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use LogicException;
use Psr\Http\Message\ResponseInterface;
use Sloop\Http\Controller\Controller;
use Sloop\Http\Request\Request;

final class UserController extends Controller
{
    public function index(): ResponseInterface
    {
        throw new LogicException('Write what index() does.');
    }

    public function find(string $id): ResponseInterface
    {
        throw new LogicException('Write what find() does.');
    }

    public function create(Request $request): ResponseInterface
    {
        throw new LogicException('Write what create() does.');
    }

    public function update(Request $request, string $id): ResponseInterface
    {
        throw new LogicException('Write what update() does.');
    }

    public function delete(string $id): ResponseInterface
    {
        throw new LogicException('Write what delete() does.');
    }
}
