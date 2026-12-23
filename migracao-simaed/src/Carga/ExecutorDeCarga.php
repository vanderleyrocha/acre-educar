<?php

namespace Acre\MigracaoSimaed\Carga;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Roda as etapas configuradas em migracao-simaed.etapas, na ordem.
 *
 * Cada etapa roda numa transação: se falhar, nada do que ela gravou fica, e
 * as etapas seguintes não rodam, porque dependem dela.
 */
final class ExecutorDeCarga
{
    public const string CONCLUIDA = 'concluida';

    public const string FALHOU = 'falhou';

    public const string INTERROMPIDA = 'interrompida';

    public function __construct(private readonly DeParaSimaed $dePara) {}

    /**
     * @return list<Etapa>
     */
    public function etapas(): array
    {
        return array_map(
            fn (string $classe) => app($classe),
            array_values(config('migracao-simaed.etapas', []))
        );
    }

    /**
     * @param  list<string>  $somente  nomes das etapas; vazio = todas
     * @return list<ResultadoCarga>
     */
    public function executar(array $somente = []): array
    {
        $etapas = $this->etapas();
        $this->validarNomes($etapas, $somente);

        $resultados = [];

        foreach ($etapas as $etapa) {
            if ($somente !== [] && !in_array($etapa->nome(), $somente, true)) {
                continue;
            }

            $resultado = $this->executarEtapa($etapa);
            $resultados[] = $resultado;

            if ($resultado->falhou()) {
                break;
            }
        }

        return $resultados;
    }

    private function executarEtapa(Etapa $etapa): ResultadoCarga
    {
        // Uma carga que ficou "em andamento" terminou sem registrar o fim
        // (erro fatal, como falta de memória, ou processo encerrado).
        DB::table('acre.carga_simaed')
            ->where('etapa', $etapa->nome())
            ->where('status', 'em_andamento')
            ->update([
                'status' => self::INTERROMPIDA,
                'mensagem' => 'A execução terminou sem registrar o fim (erro fatal ou processo encerrado). Nada do que ela gravou ficou.',
                'concluida_em' => now(),
            ]);

        $cargaId = DB::table('acre.carga_simaed')->insertGetId([
            'etapa' => $etapa->nome(),
            'status' => 'em_andamento',
            'iniciada_em' => now(),
        ]);

        $carga = new Carga($cargaId, $etapa->nome(), $this->dePara);
        $mensagem = null;

        try {
            DB::transaction(fn () => $etapa->executar($carga));
            $status = self::CONCLUIDA;
            $contadores = $carga->contadores();
        } catch (Throwable $exception) {
            report($exception);

            $status = self::FALHOU;
            // Erros de banco trazem o SQL inteiro, que pode ter megabytes.
            $mensagem = mb_strimwidth($exception->getMessage(), 0, 1000, '…');
            // A transação foi desfeita: nada foi gravado nem rejeitado.
            $contadores = ['lidas' => $carga->contadores()['lidas'], 'gravadas' => 0, 'rejeitadas' => 0];
        }

        DB::table('acre.carga_simaed')->where('id', $cargaId)->update([
            ...$contadores,
            'status' => $status,
            'mensagem' => $mensagem,
            'concluida_em' => now(),
        ]);

        return new ResultadoCarga(
            $cargaId,
            $etapa->nome(),
            $status,
            $contadores['lidas'],
            $contadores['gravadas'],
            $contadores['rejeitadas'],
            $mensagem,
        );
    }

    /**
     * @param  list<Etapa>  $etapas
     * @param  list<string>  $somente
     */
    private function validarNomes(array $etapas, array $somente): void
    {
        $validos = array_map(fn (Etapa $etapa) => $etapa->nome(), $etapas);
        $invalidos = array_diff($somente, $validos);

        if ($invalidos !== []) {
            throw new InvalidArgumentException(sprintf(
                'Etapa desconhecida: %s. Etapas disponíveis: %s.',
                implode(', ', $invalidos),
                implode(', ', $validos)
            ));
        }
    }
}
