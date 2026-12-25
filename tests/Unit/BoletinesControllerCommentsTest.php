<?php

use App\Http\Controllers\estudiantes\boletinesController;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;

function invokeGetComments(boletinesController $controller, int $periodo)
{
    $method = new ReflectionMethod($controller, 'getComments');
    $method->setAccessible(true);

    return $method->invoke($controller, $periodo);
}

beforeEach(function () {
    $this->capsule = new Capsule;
    $this->capsule->addConnection([
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ]);
    $this->capsule->setAsGlobal();
    $this->capsule->bootEloquent();
});

test('getComments devuelve el comentario cuando la tabla existe', function () {
    $this->capsule->schema()->create('comentarios_estudiante_periodo', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('estudiante_id');
        $table->unsignedBigInteger('periodo_id');
        $table->text('comentario');
        $table->timestamps();
    });

    $this->capsule->table('comentarios_estudiante_periodo')->insert([
        'estudiante_id' => 10,
        'periodo_id' => 2,
        'comentario' => 'Excelente desempeño en el periodo.',
    ]);

    $controller = new boletinesController;
    $controller->estudianteID = 10;

    $result = invokeGetComments($controller, 2);

    expect($result)->not->toBeNull()
        ->and($result->comentario)->toBe('Excelente desempeño en el periodo.');
});

test('getComments devuelve null cuando la tabla no existe (SQLite HY000 no such table)', function () {
    $controller = new boletinesController;
    $controller->estudianteID = 10;

    $result = invokeGetComments($controller, 2);

    expect($result)->toBeNull();
});

test('getComments devuelve null ante QueryException con SQLSTATE 42S02', function () {
    $this->capsule->schema()->create('comentarios_estudiante_periodo', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('estudiante_id');
        $table->unsignedBigInteger('periodo_id');
        $table->text('comentario');
    });

    $pdoException = new PDOException('Base table or view not found', 0);
    $pdoException->errorInfo = ['42S02', 1146, "Table 'sgn2024.comentarios_estudiante_periodo' doesn't exist"];

    $queryException = new QueryException(
        'mysql',
        'select `comentario` from `comentarios_estudiante_periodo`',
        [],
        $pdoException
    );

    $this->capsule->getConnection()->beforeExecuting(function () use ($queryException) {
        throw $queryException;
    });

    $controller = new boletinesController;
    $controller->estudianteID = 10;

    expect(invokeGetComments($controller, 2))->toBeNull();
});

test('getComments relanza cualquier otro QueryException', function () {
    $this->capsule->schema()->create('comentarios_estudiante_periodo', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('estudiante_id');
        $table->unsignedBigInteger('periodo_id');
        $table->text('comentario');
    });

    $pdoException = new PDOException('Access denied for user', 0);
    $pdoException->errorInfo = ['28000', 1045, 'Access denied for user'];

    $queryException = new QueryException(
        'mysql',
        'select `comentario` from `comentarios_estudiante_periodo`',
        [],
        $pdoException
    );

    $this->capsule->getConnection()->beforeExecuting(function () use ($queryException) {
        throw $queryException;
    });

    $controller = new boletinesController;
    $controller->estudianteID = 10;

    expect(fn () => invokeGetComments($controller, 2))->toThrow(QueryException::class);
});
