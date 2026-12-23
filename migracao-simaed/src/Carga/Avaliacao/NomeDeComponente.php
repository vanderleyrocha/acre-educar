<?php

namespace Acre\MigracaoSimaed\Carga\Avaliacao;

/**
 * Nome de componente normalizado em SQL: sem acentos, em maiúsculas e só com
 * letras, números e espaços simples. É a regra que decide se um item do
 * programa do SIMAED usa o componente da disciplina ou um componente próprio
 * (ver Etapas\ComponentesTurma).
 */
final class NomeDeComponente
{
    private const string COM_ACENTO = 'áàâãäéèêëíìîïóòôõöúùûüçÁÀÂÃÄÉÈÊËÍÌÎÏÓÒÔÕÖÚÙÛÜÇ';

    private const string SEM_ACENTO = 'aaaaaeeeeiiiiooooouuuucAAAAAEEEEIIIIOOOOOUUUUC';

    public static function sql(string $coluna): string
    {
        return "trim(regexp_replace(upper(translate(trim({$coluna}), '" . self::COM_ACENTO . "', '" . self::SEM_ACENTO . "')), '[^A-Z0-9]+', ' ', 'g'))";
    }

    /**
     * Verdadeiro quando o item precisa de componente próprio: sem disciplina ou
     * com nome diferente do dela.
     */
    public static function proprioSql(string $disciplinaId, string $nomeItem, string $nomeDisciplina): string
    {
        return "({$disciplinaId} IS NULL OR " . self::sql($nomeItem) . ' IS DISTINCT FROM ' . self::sql($nomeDisciplina) . ')';
    }

    /**
     * Chave do componente próprio no de-para (entidade "componente").
     */
    public static function chaveSql(string $disciplinaId, string $nomeItem): string
    {
        return "coalesce({$disciplinaId}, '0') || ':' || " . self::sql($nomeItem);
    }
}
