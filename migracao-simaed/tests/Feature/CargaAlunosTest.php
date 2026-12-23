<?php

use Acre\MigracaoSimaed\Carga\DeParaSimaed;
use Acre\MigracaoSimaed\Carga\Etapas\Alunos;
use Acre\MigracaoSimaed\Carga\ExecutorDeCarga;
use Acre\MigracaoSimaed\Conferencia\Conferencia;
use Database\Factories\LegacyInstitutionFactory;
use Database\Factories\LegacyUserFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require_once __DIR__ . '/../apoio.php';

uses(TestCase::class, DatabaseTransactions::class);

/**
 * Casos: dois cadastros da mesma pessoa (unidos pela mãe), CPF igual ao da
 * mãe, dois alunos diferentes com o mesmo CPF e um cadastro sem nome.
 * Os CPFs são válidos e fictícios.
 */
function extracaoDeAlunos(): void
{
    $colunas = ['aluno_id', 'codigo_inep', 'nome', 'nome_social', 'data_nascimento', 'sexo', 'cor_codigo', 'povo_indigena',
        'nacionalidade_codigo', 'municipio_nascimento_ibge', 'cpf', 'nis', 'cartao_sus', 'rg', 'zona_residencial'];

    acreSimaedExtracao('aluno', $colunas, [
        ['501', '111122223333', 'Maria da Silva', null, '2010-05-01', 'F', '3', null, '1', null, '52998224725', null, null, '1234', 'RURAL'],
        ['502', null, 'MARIA DA SILVA', null, '2010-05-01', 'F', '3', null, '1', null, null, '12345678901', null, null, null],
        ['503', null, 'João Pereira', null, '2011-01-01', 'M', '1', null, '1', null, '15350946056', null, null, null, 'URBANA'],
        ['504', null, 'Pedro Lima', null, '2012-02-02', 'M', '0', null, '1', null, '11144477735', null, null, null, null],
        ['505', null, 'Paulo Souza', null, '2013-03-03', 'M', '0', null, '1', null, '11144477735', null, null, null, null],
        ['506', null, null, null, '2014-04-04', 'M', '0', null, '1', null, null, null, null, null, null],
    ]);

    acreSimaedExtracao('aluno_responsavel', ['aluno_id', 'papel', 'nome', 'cpf'], [
        ['501', 'FILIACAO 1', 'Ana da Silva', null],
        ['502', 'FILIACAO 1', 'ANA DA SILVA', null],
        ['503', 'FILIACAO 1', 'Rosa Pereira', '15350946056'],
        ['503', 'FILIACAO 2', 'Carlos Pereira', null],
    ]);
}

beforeEach(function () {
    $usuario = LegacyUserFactory::new()->current()->getKey();

    config([
        'migracao-simaed.etapas' => [Alunos::class],
        'migracao-simaed.instituicao_id' => LegacyInstitutionFactory::new()->current()->getKey(),
        'migracao-simaed.usuario_id' => $usuario,
    ]);

    // O banco de testes não tem os dados iniciais: garante a raça parda.
    if (!DB::table('cadastro.raca')->where('raca_educacenso', 3)->exists()) {
        DB::table('cadastro.raca')->insert(['nm_raca' => 'Parda', 'raca_educacenso' => 3, 'idpes_cad' => $usuario, 'data_cadastro' => now(), 'ativo' => true]);
    }

    extracaoDeAlunos();
});

it('carrega os alunos, unifica a mesma pessoa e confere sem diferença', function () {
    [$resultado] = app(ExecutorDeCarga::class)->executar();

    expect([$resultado->status, $resultado->lidas, $resultado->gravadas, $resultado->rejeitadas])->toBe(['concluida', 6, 5, 1]);

    $dePara = app(DeParaSimaed::class);

    expect($dePara->buscar('aluno', 502))->toBe($dePara->buscar('aluno', 501))
        ->and(collect([501, 503, 504, 505])->map(fn ($id) => $dePara->buscar('aluno', $id))->unique())->toHaveCount(4)
        ->and($dePara->buscar('aluno', 506))->toBeNull();

    [$conferencia] = app(Conferencia::class)->executar();
    expect($conferencia['diferenca'])->toBe(0);
});

it('grava o aluno principal completado pelo cadastro unificado', function () {
    app(ExecutorDeCarga::class)->executar();

    $aluno = DB::table('pmieducar.aluno as a')
        ->join('cadastro.pessoa as p', 'p.idpes', '=', 'a.ref_idpes')
        ->join('cadastro.fisica as f', 'f.idpes', '=', 'a.ref_idpes')
        ->leftJoin('cadastro.documento as d', 'd.idpes', '=', 'a.ref_idpes')
        ->leftJoin('cadastro.fisica_raca as r', 'r.ref_idpes', '=', 'a.ref_idpes')
        ->leftJoin('cadastro.raca as c', 'c.cod_raca', '=', 'r.ref_cod_raca')
        ->where('a.cod_aluno', app(DeParaSimaed::class)->buscar('aluno', 501))
        ->first(['p.nome', 'p.tipo', 'f.data_nasc', 'f.sexo', 'f.cpf', 'f.nis_pis_pasep', 'f.zona_localizacao_censo', 'f.nome_mae', 'a.nm_mae', 'a.aluno_estado_id', 'd.rg', 'c.raca_educacenso']);

    expect((array) $aluno)->toEqual([
        'nome' => 'Maria da Silva',
        'tipo' => 'F',
        'data_nasc' => '2010-05-01',
        'sexo' => 'F',
        'cpf' => '52998224725',
        'nis_pis_pasep' => '12345678901',
        'zona_localizacao_censo' => 2,
        'nome_mae' => 'Ana da Silva',
        'nm_mae' => 'Ana da Silva',
        'aluno_estado_id' => '501',
        'rg' => '1234',
        'raca_educacenso' => 3,
    ])
        ->and(DB::table('modules.educacenso_cod_aluno')->where('cod_aluno_inep', 111122223333)->value('cod_aluno'))
        ->toBe(app(DeParaSimaed::class)->buscar('aluno', 501));
});

it('descarta CPF da mãe e CPF compartilhado, e registra os avisos', function () {
    [$resultado] = app(ExecutorDeCarga::class)->executar();
    $dePara = app(DeParaSimaed::class);
    $cpf = fn (int $id) => DB::table('pmieducar.aluno as a')->join('cadastro.fisica as f', 'f.idpes', '=', 'a.ref_idpes')
        ->where('a.cod_aluno', $dePara->buscar('aluno', $id))->value('f.cpf');

    expect($cpf(503))->toBeNull()
        ->and($cpf(504))->toBeNull()
        ->and($cpf(505))->toBeNull()
        ->and(DB::table('acre.carga_aviso')->where('carga_id', $resultado->cargaId)->orderBy('id_simaed')->pluck('tipo', 'id_simaed')->all())
        ->toBe(['502' => 'unificado', '503' => 'cpf_descartado', '504' => 'cpf_conflito', '505' => 'cpf_conflito']);
});

it('religa a auditoria do núcleo depois da carga', function () {
    $estado = fn () => DB::table('pg_trigger')->whereRaw("tgfoid = to_regprocedure('public.audit()')")
        ->whereRaw("tgrelid = 'cadastro.pessoa'::regclass")->value('tgenabled');

    $antes = $estado();
    app(ExecutorDeCarga::class)->executar();

    expect($estado())->toBe($antes);
});

it('não duplica nada quando a carga roda de novo', function () {
    app(ExecutorDeCarga::class)->executar();

    $contar = fn () => [
        DB::table('cadastro.pessoa')->count(),
        DB::table('cadastro.fisica')->count(),
        DB::table('pmieducar.aluno')->count(),
        DB::table('modules.educacenso_cod_aluno')->count(),
        DB::table('cadastro.fisica_raca')->count(),
    ];

    $antes = $contar();
    [$segunda] = app(ExecutorDeCarga::class)->executar();

    expect($contar())->toBe($antes)
        ->and($segunda->status)->toBe(ExecutorDeCarga::CONCLUIDA);
});
