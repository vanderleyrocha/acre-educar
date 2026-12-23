<?php

use Acre\MigracaoSimaed\Carga\Pessoas\Identidade;
use Acre\MigracaoSimaed\Carga\Pessoas\UnificacaoDeAlunos;

/**
 * Monta um aluno com valores padrão. Os CPFs dos testes são válidos.
 */
function alunoDeTeste(string $id, array $dados = []): array
{
    return $dados + [
        'id' => $id,
        'nome' => 'Maria da Silva',
        'nascimento' => '2010-05-01',
        'inep' => null,
        'cpf' => null,
        'mae' => null,
        'cpfs_filiacao' => [],
    ];
}

it('valida o CPF pelos dígitos verificadores', function () {
    expect(Identidade::cpf('529.982.247-25'))->toBe('52998224725')
        ->and(Identidade::cpf('52998224724'))->toBeNull()
        ->and(Identidade::cpf('11111111111'))->toBeNull()
        ->and(Identidade::cpf('123'))->toBeNull()
        ->and(Identidade::cpf(null))->toBeNull();
});

it('normaliza nomes para comparação', function () {
    expect(Identidade::nome('  José  da   Conceição '))->toBe('JOSE DA CONCEICAO')
        ->and(Identidade::nome(''))->toBeNull();
});

it('une cadastros com mesmo nome, nascimento e INEP, e escolhe como principal o que tem INEP', function () {
    $unificacao = new UnificacaoDeAlunos([
        alunoDeTeste('10', ['inep' => '123456789012']),
        alunoDeTeste('20', ['nome' => 'MARIA DA SILVA ', 'inep' => '123456789012']),
        alunoDeTeste('30', ['nome' => 'Outra Pessoa']),
    ]);

    expect($unificacao->grupos())->toBe(['20' => ['20', '10'], '30' => ['30']]);
});

it('une pelo nome da mãe quando não há INEP nem CPF', function () {
    $unificacao = new UnificacaoDeAlunos([
        alunoDeTeste('1', ['mae' => 'Ana Souza']),
        alunoDeTeste('2', ['mae' => 'ANA  SOUZA']),
    ]);

    expect($unificacao->grupos())->toBe(['2' => ['2', '1']]);
});

it('não une homônimos com mesmo nascimento sem chave em comum', function () {
    $unificacao = new UnificacaoDeAlunos([
        alunoDeTeste('1', ['mae' => 'Ana Souza']),
        alunoDeTeste('2', ['mae' => 'Beatriz Lima']),
    ]);

    expect($unificacao->grupos())->toHaveCount(2);
});

it('descarta o CPF compartilhado por pessoas diferentes e não as une', function () {
    $unificacao = new UnificacaoDeAlunos([
        alunoDeTeste('1', ['nome' => 'João', 'cpf' => '52998224725']),
        alunoDeTeste('2', ['nome' => 'Pedro', 'cpf' => '52998224725']),
    ]);

    expect($unificacao->grupos())->toHaveCount(2)
        ->and($unificacao->chaves('1')['cpf'])->toBeNull()
        ->and($unificacao->chaves('2')['cpf'])->toBeNull()
        ->and($unificacao->avisos()['1'][0]['tipo'])->toBe('cpf_conflito')
        ->and($unificacao->avisos()['1'][0]['detalhe'])->toBe(['alunos' => ['2']]);
});

it('mantém o CPF repetido quando é da mesma pessoa e une os cadastros', function () {
    $unificacao = new UnificacaoDeAlunos([
        alunoDeTeste('1', ['cpf' => '52998224725']),
        alunoDeTeste('2', ['cpf' => '529.982.247-25']),
    ]);

    expect($unificacao->grupos())->toBe(['2' => ['2', '1']])
        ->and($unificacao->chaves('1')['cpf'])->toBe('52998224725')
        ->and($unificacao->avisos())->toBe([]);
});

it('descarta o CPF igual ao de uma filiação do próprio aluno', function () {
    $unificacao = new UnificacaoDeAlunos([
        alunoDeTeste('1', ['cpf' => '52998224725', 'cpfs_filiacao' => ['52998224725']]),
    ]);

    expect($unificacao->chaves('1')['cpf'])->toBeNull()
        ->and($unificacao->avisos()['1'][0]['tipo'])->toBe('cpf_descartado');
});

it('une em cadeia: INEP liga o primeiro ao segundo, a mãe liga o segundo ao terceiro', function () {
    $unificacao = new UnificacaoDeAlunos([
        alunoDeTeste('1', ['inep' => '111']),
        alunoDeTeste('2', ['inep' => '111', 'mae' => 'Ana']),
        alunoDeTeste('3', ['mae' => 'Ana']),
    ]);

    expect($unificacao->grupos())->toBe(['2' => ['2', '1', '3']]);
});
