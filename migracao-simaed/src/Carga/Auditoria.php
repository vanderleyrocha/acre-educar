<?php

namespace Acre\MigracaoSimaed\Carga;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Suspensão da auditoria do núcleo durante cargas em lote.
 *
 * O i-Educar grava antes e depois de cada linha em public.ieducar_audit, por
 * trigger. Numa carga de centenas de milhares de linhas, isso dobra o volume
 * gravado sem ganho de rastreio: a origem de cada registro já fica no
 * de-para, nas rejeições e nos avisos da carga.
 *
 * Com migracao-simaed.suspender_auditoria = true, os triggers de auditoria das
 * tabelas informadas ficam desligados durante a carga e são religados no fim.
 * Como a etapa roda numa transação, uma falha desfaz também o desligamento.
 * Enquanto isso, as tabelas ficam bloqueadas para escrita por outras sessões.
 */
final class Auditoria
{
    /**
     * @param  list<string>  $tabelas  nomes qualificados, como cadastro.pessoa
     */
    public static function suspensa(array $tabelas, Closure $carga): mixed
    {
        if (!config('migracao-simaed.suspender_auditoria', true)) {
            return $carga();
        }

        $triggers = self::triggers($tabelas);

        foreach ($triggers as $trigger) {
            DB::statement("ALTER TABLE {$trigger->tabela} DISABLE TRIGGER \"{$trigger->nome}\"");
        }

        // Se a carga falhar, a transação já está interrompida: religar os
        // triggers daria outro erro e esconderia o original. O rollback da
        // transação desfaz o desligamento.
        $resultado = $carga();

        foreach ($triggers as $trigger) {
            DB::statement("ALTER TABLE {$trigger->tabela} ENABLE TRIGGER \"{$trigger->nome}\"");
        }

        return $resultado;
    }

    /**
     * @param  list<string>  $tabelas
     * @return list<object{tabela: string, nome: string}>
     */
    private static function triggers(array $tabelas): array
    {
        if ($tabelas === []) {
            return [];
        }

        $existe = DB::selectOne("SELECT to_regprocedure('public.audit()') IS NOT NULL AS existe")->existe;

        if (!$existe) {
            return [];
        }

        $lista = implode(', ', array_fill(0, count($tabelas), '?::regclass'));

        return DB::select(
            "SELECT t.tgrelid::regclass::text AS tabela, t.tgname AS nome
               FROM pg_trigger t
              WHERE t.tgfoid = 'public.audit()'::regprocedure
                AND NOT t.tgisinternal
                AND t.tgrelid IN ({$lista})",
            $tabelas
        );
    }
}
