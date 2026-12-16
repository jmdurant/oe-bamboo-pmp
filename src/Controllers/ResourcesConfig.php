<?php

/*
 *
 *   package   OpenEMR
 *   link      http://www.open-emr.org
 *   author    Sherwin Gaddis <sherwingaddis@gmail.com>
 *   Copyright (c)
 *   GNU General Public License 3
 */

namespace Juggernaut\Module\Bamboo\Controllers;

use OpenEMR\Common\Crypto\CryptoGen;
use Juggernaut\Module\Bamboo\SimClinicNow;

require_once __DIR__ . '/../SimClinicNow.php';

class ResourcesConfig
{
    public function storeConnectionData($data)
    {
        $cryptoGen = new CryptoGen();
        $password = $cryptoGen->encryptStandard($data['password'], null, 'database');
        $username = $data['username'];

        return sqlStatement("INSERT INTO `module_bamboo_credentials` (`id`, `username`, `password`, `date`) VALUES (?, ?, ?, ?)", [null, $username, $password, SimClinicNow::realSql()]);
    }

    public function getConnectionData()
    {
        return sqlQuery("SELECT * FROM `module_bamboo_credentials`");
    }
}
