<?php

/**
 * -------------------------------------------------------------------------
 * More Fields plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * @copyright Copyright (C) 2026 Matheus Schmidt
 * @license   GPLv2+ https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation; either version 2 of the License, or (at your option)
 * any later version. See the LICENSE file.
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Morefields;

use AuthLDAP;
use CommonDBTM;
use User;

/**
 * Mapeamento "atributo do LDAP/AD -> campo do plugin no usuário", por servidor LDAP.
 *
 * O GLPI não permite estender a lista de campos da aba "Usuários" do LDAP, então o plugin:
 *  - acrescenta um bloco ao formulário dessa aba (POST_ITEM_FORM) e grava o mapa em tabela própria;
 *  - pede o atributo ao LDAP (RETRIEVE_MORE_FIELD_FROM_LDAP) e, com o resultado já resolvido pelo
 *    core (inclusive expressões %{attr}), guarda o valor para ser gravado junto do usuário
 *    (RETRIEVE_MORE_DATA_FROM_LDAP + Injector::pre).
 */
final class LdapMapping
{
    public const TABLE = 'glpi_plugin_morefields_ldapmappings';

    /** Prefixo das chaves que o plugin acrescenta aos campos do usuário durante a leitura do LDAP. */
    private const KEY = '_morefields_ldap_';

    /** Tipos que um texto vindo do LDAP consegue preencher. */
    private const TYPES = [
        FieldType::TEXT, FieldType::TEXTAREA, FieldType::NUMBER, FieldType::DECIMAL, FieldType::URL,
        FieldType::DATE, FieldType::DATETIME, FieldType::YESNO, FieldType::CHOICE, FieldType::MULTICHOICE,
    ];

    /** @var array<string, array<int, array{type: string, values: array}>> login (minúsculo) => gravações */
    private static array $pending = [];

    /** Campos ativos do plugin que valem para usuário e aceitam valor de texto. @return array<int, array> def_id => linha */
    public static function mappableFields(): array
    {
        global $DB;

        $fields = [];
        foreach ($DB->request(['FROM' => FieldDefinition::getTable(), 'WHERE' => ['is_active' => 1, 'type' => self::TYPES], 'ORDER' => 'label']) as $row) {
            if (Binding::fieldAppliesTo((int) $row['id'], User::class)) {
                $fields[(int) $row['id']] = $row;
            }
        }

        return $fields;
    }

    /** @return array<int, string> def_id => atributo/expressão */
    public static function load(int $authldaps_id): array
    {
        global $DB;

        $map = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['authldaps_id' => $authldaps_id]]) as $row) {
            $map[(int) $row['plugin_morefields_fielddefinitions_id']] = (string) $row['ldap_field'];
        }

        return $map;
    }

    // ------------------------------------------------------------------ tela

    /** Bloco extra da aba "Usuários" do formulário do servidor LDAP. */
    public static function postItemForm(CommonDBTM $item): void
    {
        if (!$item instanceof AuthLDAP || $item->isNewItem() || !str_ends_with((string) ($_GET['_glpi_tab'] ?? ''), '$2')) {
            return;
        }
        $fields = self::mappableFields();
        if ($fields === []) {
            return;
        }
        $map = self::load((int) $item->getID());

        // Mesma estrutura do GLPI (generic_show_form + fields_macros): rótulo à esquerda, campo à direita, duas colunas.
        $html  = '<div class="mf-ldap-mapping card-body d-flex flex-wrap border-top mx-n2 pt-3"><div class="col-12 flex-column">';
        $html .= '<h3 class="text-center mb-3"><i class="ti ti-forms me-1"></i>' . __s('Campos adicionais (More Fields)', 'morefields') . '</h3>';
        $html .= '<div class="row flex-row align-items-start">';
        foreach ($fields as $id => $field) {
            $html .= '<div class="form-field row align-items-center col-12 col-sm-6 mb-2">'
                . '<label class="col-form-label col-xxl-5 text-xxl-end" for="mf-ldap-' . $id . '">' . htmlescape($field['label']) . '</label>'
                . '<div class="col-xxl-7 field-container"><input type="text" class="form-control" id="mf-ldap-' . $id . '" name="_morefields_ldap[' . $id . ']" maxlength="255" value="' . htmlescape($map[$id] ?? '') . '"></div>'
                . '</div>';
        }
        $html .= '</div><div class="text-center text-info-emphasis mt-2">'
            . __s('Informe o atributo do LDAP/AD (ex.: company, department, extensionAttribute1) ou uma expressão com %{atributo}. Deixe em branco para não preencher.', 'morefields')
            . '</div></div></div>';

        echo $html;
    }

    /** Grava o mapa postado junto com o formulário do servidor LDAP. */
    public static function preItemUpdate(CommonDBTM $item): void
    {
        global $DB;

        $posted = $item->input['_morefields_ldap'] ?? null;
        unset($item->input['_morefields_ldap']);
        if (!$item instanceof AuthLDAP || !is_array($posted)) {
            return;
        }

        $id       = (int) $item->getID();
        $fields   = self::mappableFields();
        $previous = self::load($id);
        $changed  = false;
        foreach ($posted as $def_id => $attr) {
            $def_id = (int) $def_id;
            if (!isset($fields[$def_id]) || !is_string($attr)) {
                continue;
            }
            $attr = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $attr) ?? ''), 0, 255);
            if (($previous[$def_id] ?? '') === $attr) {
                continue;
            }
            $DB->delete(self::TABLE, ['authldaps_id' => $id, 'plugin_morefields_fielddefinitions_id' => $def_id]);
            if ($attr !== '') {
                $DB->insert(self::TABLE, ['authldaps_id' => $id, 'plugin_morefields_fielddefinitions_id' => $def_id, 'ldap_field' => $attr]);
            }
            $changed = true;
        }
        // Sem coluna própria alterada o core não salva nem avisa: date_mod garante o "salvo com sucesso".
        if ($changed && array_key_exists('date_mod', $item->fields)) {
            $item->input['date_mod'] = $_SESSION['glpi_currenttime'];
        }
    }

    public static function itemPurge(CommonDBTM $item): void
    {
        global $DB;
        $DB->delete(self::TABLE, ['authldaps_id' => (int) $item->getID()]);
    }

    public static function purgeField(int $def_id): void
    {
        global $DB;
        $DB->delete(self::TABLE, ['plugin_morefields_fielddefinitions_id' => $def_id]);
    }

    // -------------------------------------------------------- leitura do LDAP

    /** RETRIEVE_MORE_FIELD_FROM_LDAP: pede ao LDAP os atributos mapeados. */
    public static function moreFields(array $fields): array
    {
        $server = self::currentServerId();
        if ($server > 0) {
            foreach (self::load($server) as $def_id => $attr) {
                $fields[self::KEY . $def_id] = self::lowercaseAttributes($attr);
            }
        }

        return $fields;
    }

    /**
     * O PHP devolve os nomes dos atributos em minúsculas (extensionAttribute1 -> extensionattribute1) e o
     * core compara com o texto digitado: normaliza o atributo e o que está dentro de %{ }, sem mexer no resto.
     */
    private static function lowercaseAttributes(string $map): string
    {
        if (preg_match('/%{.*}/U', $map)) {
            return preg_replace_callback('/%{(.*)}/U', fn($m) => '%{' . mb_strtolower($m[1]) . '}', $map) ?? $map;
        }

        return mb_strtolower($map);
    }

    /** RETRIEVE_MORE_DATA_FROM_LDAP: transforma o que o core já leu em gravações para o usuário. */
    public static function moreData(array $fields): array
    {
        $login = strtolower((string) ($fields['name'] ?? ''));
        if ($login === '') {
            return $fields;
        }
        $defs   = self::mappableFields();
        $writes = [];
        foreach ($fields as $key => $value) {
            if (!is_string($key) || !str_starts_with($key, self::KEY)) {
                continue;
            }
            $def_id = (int) substr($key, strlen(self::KEY));
            if (isset($defs[$def_id])) {
                // vazio no LDAP limpa o campo, como o core faz com os campos nativos
                $writes[$def_id] = ['type' => $defs[$def_id]['type'], 'values' => self::convert($defs[$def_id], (string) $value)];
            }
            unset($fields[$key]);
        }
        if ($writes !== []) {
            self::$pending[$login] = $writes;
        }

        return $fields;
    }

    /** Gravações pendentes (vindas da leitura do LDAP) de um usuário; consome o que devolve. */
    public static function takePending(CommonDBTM $item): array
    {
        if (self::$pending === [] || !$item instanceof User) {
            return [];
        }
        $login = strtolower((string) ($item->input['name'] ?? $item->fields['name'] ?? ''));
        $writes = self::$pending[$login] ?? [];
        unset(self::$pending[$login]);

        return $writes;
    }

    /** O hook não recebe o servidor: pega do getFromLDAP() que está em execução. */
    private static function currentServerId(): int
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 12) as $frame) {
            if (($frame['function'] ?? '') === 'getFromLDAP' && ($frame['object'] ?? null) instanceof User) {
                return (int) (($frame['args'][1] ?? [])['id'] ?? 0);
            }
        }

        return 0;
    }

    /** Texto do LDAP -> valores do tipo do campo (listas casam pelo nome da opção). */
    private static function convert(array $def, string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }
        $type = (string) $def['type'];
        switch ($type) {
            case FieldType::CHOICE:
            case FieldType::MULTICHOICE:
                $config  = json_decode((string) $def['config'], true) ?: [];
                $choices = array_map('mb_strtolower', FieldType::getChoices($config));
                $parts   = $type === FieldType::MULTICHOICE ? preg_split('/\s*[;,|]\s*/', $text) : [$text];
                $ids     = [];
                foreach ($parts as $part) {
                    $id = array_search(mb_strtolower($part), $choices, true);
                    if ($id !== false) {
                        $ids[] = (int) $id;
                    }
                }

                return FieldType::normalize($type, array_values(array_unique($ids)));
            case FieldType::YESNO:
                $yes = ['1', 'true', 'yes', 'sim', 's', 'y'];
                $no  = ['0', 'false', 'no', 'não', 'nao', 'n'];
                $low = mb_strtolower($text);

                return FieldType::normalize($type, in_array($low, $yes, true) ? 1 : (in_array($low, $no, true) ? 0 : ''));
            case FieldType::DATE:
            case FieldType::DATETIME:
                // formato do LDAP: 20260131120000.0Z (AD e OpenLDAP)
                if (preg_match('/^(\d{4})(\d{2})(\d{2})(?:(\d{2})(\d{2})(\d{2})?)?/', $text, $m)) {
                    $text = $type === FieldType::DATE
                        ? "{$m[1]}-{$m[2]}-{$m[3]}"
                        : "{$m[1]}-{$m[2]}-{$m[3]} " . ($m[4] ?? '00') . ':' . ($m[5] ?? '00') . ':' . ($m[6] ?? '00');
                }

                return FieldType::normalize($type, $text);
            default:
                return FieldType::normalize($type, $text);
        }
    }
}
