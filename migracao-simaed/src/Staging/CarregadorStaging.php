<?php

namespace Acre\MigracaoSimaed\Staging;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Pdo\Pgsql;
use RuntimeException;
use Throwable;

/**
 * Carrega uma view exportada do SIMAED na área intermediária (schema simaed).
 *
 * A tabela simaed.<view> é recriada a cada carga, com todas as colunas em
 * texto, e preenchida por COPY em lotes. Cada carga fica registrada em
 * acre.extracao_simaed.
 */
final class CarregadorStaging
{
    public function __construct(private readonly int $tamanhoLote = 5000)
    {
        if ($tamanhoLote < 1) {
            throw new InvalidArgumentException('O tamanho do lote precisa ser positivo.');
        }
    }

    /**
     * @return int linhas carregadas
     */
    public function carregar(string $view, string $diretorio): int
    {
        Staging::validarNome($view);

        $colunas = array_column(ArquivoBcp::lerColunas("{$diretorio}/{$view}.cols"), 'nome');
        array_walk($colunas, fn (string $coluna) => Staging::validarNome($coluna));

        $arquivo = "{$diretorio}/{$view}.dat";

        if (!is_file($arquivo)) {
            throw new RuntimeException("Arquivo de dados não encontrado: {$arquivo}");
        }

        $extracaoId = DB::table('acre.extracao_simaed')->insertGetId([
            'view' => $view,
            'arquivo' => $arquivo,
            'status' => 'em_andamento',
            'iniciada_em' => now(),
        ]);

        try {
            $total = $this->copiarArquivo($view, $colunas, $arquivo);
        } catch (Throwable $exception) {
            DB::table('acre.extracao_simaed')->where('id', $extracaoId)->update([
                'status' => 'falhou',
                'mensagem' => $exception->getMessage(),
                'concluida_em' => now(),
            ]);

            throw $exception;
        }

        DB::table('acre.extracao_simaed')->where('id', $extracaoId)->update([
            'status' => 'concluida',
            'linhas' => $total,
            'concluida_em' => now(),
        ]);

        return $total;
    }

    /**
     * Converte um valor para o formato texto do COPY do PostgreSQL.
     */
    public static function paraCopy(?string $valor): string
    {
        if ($valor === null) {
            return '\N';
        }

        return strtr($valor, [
            '\\' => '\\\\',
            "\t" => '\t',
            "\n" => '\n',
            "\r" => '\r',
        ]);
    }

    /**
     * @param  list<string>  $colunas
     */
    private function copiarArquivo(string $view, array $colunas, string $arquivo): int
    {
        $tabela = Staging::tabela($view);
        $definicao = implode(', ', array_map(fn ($coluna) => "\"{$coluna}\" text", $colunas));
        $lista = implode(', ', array_map(fn ($coluna) => "\"{$coluna}\"", $colunas));
        $esperado = count($colunas);

        DB::statement("DROP TABLE IF EXISTS {$tabela}");
        DB::statement("CREATE TABLE {$tabela} ({$definicao})");

        $total = 0;
        $lote = [];

        foreach (ArquivoBcp::lerLinhas($arquivo) as $numero => $valores) {
            if (count($valores) !== $esperado) {
                throw new RuntimeException(sprintf(
                    '%s: a linha %d tem %d campos, mas a view tem %d colunas.',
                    $view,
                    $numero,
                    count($valores),
                    $esperado
                ));
            }

            $lote[] = implode("\t", array_map(self::paraCopy(...), $valores));

            if (count($lote) >= $this->tamanhoLote) {
                $total += $this->copiar($tabela, $lista, $lote);
                $lote = [];
            }
        }

        if ($lote !== []) {
            $total += $this->copiar($tabela, $lista, $lote);
        }

        DB::statement("ANALYZE {$tabela}");

        return $total;
    }

    /**
     * @param  list<string>  $linhas
     */
    private function copiar(string $tabela, string $colunas, array $linhas): int
    {
        $pdo = DB::connection()->getPdo();

        // "\\\\N" é o valor padrão do PDO: vira \N no comando COPY.
        $ok = $pdo instanceof Pgsql
            ? $pdo->copyFromArray($tabela, $linhas, "\t", '\\\\N', $colunas)
            : $pdo->pgsqlCopyFromArray($tabela, $linhas, "\t", '\\\\N', $colunas);

        if (!$ok) {
            throw new RuntimeException("Falha no COPY para {$tabela}.");
        }

        return count($linhas);
    }
}
