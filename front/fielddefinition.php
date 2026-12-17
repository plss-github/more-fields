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

use GlpiPlugin\Morefields\AdminForm;
use GlpiPlugin\Morefields\FieldDefinition;

// Mesmo direito exigido por AdminForm (mantido aqui para ficar explícito no endpoint).
Session::checkRight('config', READ);

AdminForm::list(FieldDefinition::class, 'fielddefinition');
