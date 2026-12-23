<?php

namespace Acre\MigracaoSimaed\Conecta;

use Dotenv\Dotenv;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

/**
 * Copia do Conecta (MySQL) para conecta.matricula as colunas de controle das
 * matrículas de um ano, para a conferência da migração.
 *
 * A conexão usa as credenciais do .env do próprio Conecta, lidas na hora: nada
 * é copiado para a configuração do i-Educar. A sessão no MySQL é aberta só
 * para leitura.
 *
 * A leitura é feita por PDO, fora da camada de conexões do Laravel: o pacote
 * staudenmeir/laravel-cte, usado pelo núcleo, substitui a conexão MySQL por
 * uma classe que chama setFetchMode(), que o Laravel 13 não tem mais.
 */
final class RetratoConecta
{
    private const string CONSULTA = <<<'SQL'
        SELECT id_matricula_simaed, ra, censo, cod_turma, nivel, modalidade, etapa, tipo_matricula, rede,
               exclusivo_aee, situacao_matricula, data_matricula, data_encerramento
          FROM stg_simaed_alunos_matriculas
         WHERE ano_referencia = ? AND id_matricula_simaed IS NOT NULL
         ORDER BY id
    SQL;

    /**
     * @return array{linhas: int, dados_ate: string|null, banco: string}
     */
    public function copiar(int $ano, string $arquivoEnv): array
    {
        [$pdo, $banco] = $this->conectar($arquivoEnv);

        $consulta = $pdo->prepare('SELECT max(updated_at) FROM stg_simaed_alunos_matriculas WHERE ano_referencia = ?');
        $consulta->execute([$ano]);
        $dadosAte = $consulta->fetchColumn() ?: null;

        $consulta = $pdo->prepare(self::CONSULTA);
        $consulta->execute([$ano]);

        $total = 0;

        DB::transaction(function () use ($consulta, $ano, $banco, $dadosAte, &$total) {
            DB::table('conecta.matricula')->where('ano', $ano)->delete();

            $lote = [];

            while ($l = $consulta->fetch(PDO::FETCH_ASSOC)) {
                $lote[] = [
                    'ano' => $ano,
                    'id_matricula_simaed' => $l['id_matricula_simaed'],
                    'ra' => $l['ra'],
                    'censo' => $l['censo'],
                    'cod_turma' => $l['cod_turma'],
                    'nivel' => $l['nivel'],
                    'modalidade' => $l['modalidade'],
                    'etapa' => $l['etapa'],
                    'tipo_matricula' => $l['tipo_matricula'],
                    'rede' => $l['rede'],
                    'exclusivo_aee' => $l['exclusivo_aee'],
                    'situacao' => $l['situacao_matricula'],
                    'data_matricula' => $l['data_matricula'],
                    'data_encerramento' => $l['data_encerramento'],
                ];

                // 2.000 linhas × 14 colunas, abaixo do limite de 65.535 parâmetros.
                if (count($lote) === 2000) {
                    DB::table('conecta.matricula')->insert($lote);
                    $total += count($lote);
                    $lote = [];
                }
            }

            if ($lote !== []) {
                DB::table('conecta.matricula')->insert($lote);
                $total += count($lote);
            }

            DB::table('acre.retrato_conecta')->insert([
                'ano' => $ano,
                'banco' => $banco,
                'linhas' => $total,
                'dados_ate' => $dadosAte,
                'extraido_em' => now(),
            ]);
        });

        return ['linhas' => $total, 'dados_ate' => $dadosAte, 'banco' => $banco];
    }

    /**
     * Abre a conexão só de leitura a partir do .env do Conecta.
     *
     * @return array{PDO, string}
     */
    private function conectar(string $arquivoEnv): array
    {
        if (!is_file($arquivoEnv)) {
            throw new RuntimeException("Arquivo .env do Conecta não encontrado: {$arquivoEnv}");
        }

        $valores = Dotenv::parse((string) file_get_contents($arquivoEnv));

        if (($valores['DB_CONNECTION'] ?? 'mysql') !== 'mysql') {
            throw new RuntimeException('O .env informado não aponta para um banco MySQL.');
        }

        $banco = (string) ($valores['DB_DATABASE'] ?? '');

        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $valores['DB_HOST'] ?? '127.0.0.1', $valores['DB_PORT'] ?? '3306', $banco),
            $valores['DB_USERNAME'] ?? '',
            $valores['DB_PASSWORD'] ?? '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        $pdo->exec('SET SESSION TRANSACTION READ ONLY');

        return [$pdo, $banco];
    }
}
