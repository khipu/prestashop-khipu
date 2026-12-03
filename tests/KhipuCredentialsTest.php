<?php

use PHPUnit\Framework\TestCase;

/**
 * API Key y llave secreta enmascaradas en el panel. Ver KhipuCredentials.
 */
class KhipuCredentialsTest extends TestCase
{
    const KEY = 'clave-real-0123456789abcdef';
    const SECRET = 'llave-secreta-real-fedcba9876';

    /** assertMatchesRegularExpression() no existe en PHPUnit 8.5 (y assertRegExp() ya no en 10). */
    private function assertMatches($pattern, $subject)
    {
        $this->assertSame(1, preg_match($pattern, $subject), 'No calza ' . $pattern);
    }

    private function source($path)
    {
        return (string) file_get_contents(dirname(__FILE__) . '/../' . $path);
    }

    public function testSoloAsteriscosConservaLoGuardado()
    {
        $this->assertSame(self::KEY, KhipuCredentials::effective('******', self::KEY));
        $this->assertSame(self::KEY, KhipuCredentials::effective('*', self::KEY));
        $this->assertSame(self::KEY, KhipuCredentials::effective('**********', self::KEY));
        $this->assertSame(self::KEY, KhipuCredentials::effective(' ****** ', self::KEY));
    }

    public function testUnValorNuevoSeGuardaSinEspaciosSobrantes()
    {
        $this->assertSame('otra-clave', KhipuCredentials::effective('  otra-clave ', self::KEY));
        // Asteriscos mezclados con otra cosa no son la máscara.
        $this->assertSame('ab**cd', KhipuCredentials::effective('ab**cd', self::KEY));
    }

    public function testVacioBorraLaCredencial()
    {
        $this->assertSame('', KhipuCredentials::effective('', self::KEY));
        $this->assertSame('', KhipuCredentials::effective('   ', self::KEY));
    }

    public function testCampoAusenteONoTextoNoSeToca()
    {
        $this->assertNull(KhipuCredentials::effective(null, self::KEY));
        $this->assertNull(KhipuCredentials::effective(array('x'), self::KEY));
        $this->assertNull(KhipuCredentials::effective(false, self::KEY));
    }

    public function testElCampoMuestraLaMascaraSoloSiHayCredencial()
    {
        $this->assertSame('******', KhipuCredentials::display(self::KEY));
        $this->assertSame('', KhipuCredentials::display(''));
        $this->assertSame('', KhipuCredentials::display(false));
        $this->assertSame('', KhipuCredentials::display(null));
        $this->assertTrue(KhipuCredentials::isMasked(KhipuCredentials::display(self::KEY)));
    }

    public function testGuardarConAsteriscosNoEsCambioDeCuenta()
    {
        $r = KhipuCredentials::resolveSubmitted('******', '******', '12345', self::KEY, self::SECRET, '12345');
        $this->assertSame(
            array('apiKey' => self::KEY, 'secretCode' => self::SECRET, 'merchantID' => '12345', 'changed' => false),
            $r
        );
    }

    public function testCredencialGuardadaConEspaciosYMascaraNoEsCambioDeCuenta()
    {
        $r = KhipuCredentials::resolveSubmitted('******', '******', '12345', ' ' . self::KEY . "\n", ' ' . self::SECRET, ' 12345 ');
        $this->assertSame(self::KEY, $r['apiKey']);
        $this->assertSame(self::SECRET, $r['secretCode']);
        $this->assertFalse($r['changed']);
    }

    public function testApiKeyNuevaEsCambioDeCuenta()
    {
        $r = KhipuCredentials::resolveSubmitted('otra-clave', '******', '12345', self::KEY, self::SECRET, '12345');
        $this->assertSame('otra-clave', $r['apiKey']);
        $this->assertSame(self::SECRET, $r['secretCode']);
        $this->assertTrue($r['changed']);
    }

    public function testIdDeCobradorNuevoConAsteriscosEsCambioDeCuenta()
    {
        $r = KhipuCredentials::resolveSubmitted('******', '******', '99999', self::KEY, self::SECRET, '12345');
        $this->assertSame(self::KEY, $r['apiKey']);
        $this->assertTrue($r['changed']);
    }

    public function testSoloLaLlaveSecretaNuevaNoEsCambioDeCuenta()
    {
        // La cuenta la definen API Key e ID de cobrador (como antes): la llave
        // secreta solo firma los avisos.
        $r = KhipuCredentials::resolveSubmitted('******', 'llave-nueva', '12345', self::KEY, self::SECRET, '12345');
        $this->assertSame('llave-nueva', $r['secretCode']);
        $this->assertFalse($r['changed']);
    }

    public function testApiKeyVaciaBorraYEsCambioDeCuenta()
    {
        $r = KhipuCredentials::resolveSubmitted('', '', '12345', self::KEY, self::SECRET, '12345');
        $this->assertSame('', $r['apiKey']);
        $this->assertSame('', $r['secretCode']);
        $this->assertTrue($r['changed']);
    }

    public function testElOtroPanelNoTocaLasCredenciales()
    {
        $r = KhipuCredentials::resolveSubmitted(null, null, null, self::KEY, self::SECRET, '12345');
        $this->assertSame(
            array('apiKey' => null, 'secretCode' => null, 'merchantID' => null, 'changed' => false),
            $r
        );
    }

    public function testElGuardadoUsaLosValoresEfectivosYSoloBorraMediosSiCambioLaCuenta()
    {
        $module = $this->source('khipupayment.php');
        $start = strpos($module, 'public function getContent()');
        $save = substr($module, $start, strpos($module, '$shopDomainSsl', $start) - $start);

        $this->assertStringContainsString('KhipuCredentials::resolveSubmitted(', $save);
        $this->assertStringContainsString("\$credentialsChanged = \$credentials['changed'];", $save);
        $this->assertStringContainsString("Configuration::updateValue('KHIPU_API_KEY', \$credentials['apiKey']);", $save);
        $this->assertStringContainsString("Configuration::updateValue('KHIPU_SECRETCODE', \$credentials['secretCode']);", $save);
        $this->assertStringContainsString("Configuration::updateValue('KHIPU_MERCHANTID', \$credentials['merchantID']);", $save);
        // Ningún valor crudo del formulario llega a la configuración ni a la comparación.
        $this->assertStringNotContainsString("trim(Tools::getValue('apiKey'))", $save);
        $this->assertStringNotContainsString("trim(Tools::getValue('secretCode'))", $save);
        $this->assertStringNotContainsString('KhipuMethods::credentialsChanged(', $save);
        // Habilitados y revisados se borran solo con un cambio de cuenta.
        $this->assertSame(1, substr_count($save, "Configuration::deleteByName('KHIPU_ENABLED_METHODS');"));
        $this->assertSame(1, substr_count($save, "Configuration::deleteByName('KHIPU_REVIEWED_METHODS');"));
        $this->assertMatches(
            "/if \\(\\\$credentialsChanged\\) \\{\\s*Configuration::deleteByName\\('KHIPU_ENABLED_METHODS'\\);\\s*Configuration::deleteByName\\('KHIPU_REVIEWED_METHODS'\\);\\s*\\}/",
            $save
        );
        // Las consultas a Khipu tras guardar usan lo guardado (el valor efectivo).
        $this->assertStringContainsString("\$this->apiKey = Configuration::get('KHIPU_API_KEY');", $save);
    }

    public function testLaPaginaDelPanelNoRecibeLasCredenciales()
    {
        $module = $this->source('khipupayment.php');
        $params = substr($module, strpos($module, '$params = array('), 2000);
        $params = substr($params, 0, strpos($params, ');'));
        $this->assertStringContainsString("'data_apikey_display' => KhipuCredentials::display(\$this->apiKey)", $params);
        $this->assertStringContainsString("'data_secretcode_display' => KhipuCredentials::display(\$this->secretCode)", $params);
        // Fuera de los usos permitidos (máscara y booleanos), ninguna credencial
        // aparece en lo que se pasa a la plantilla, con o sin conversión.
        $allowed = array(
            'KhipuCredentials::display($this->apiKey)',
            'KhipuCredentials::display($this->secretCode)',
            "'' !== trim((string) \$this->apiKey)",
            '(null === $accountMethods) && $this->apiKey && $this->merchantID ? true : false',
        );
        $rest = str_replace($allowed, '', $params);
        $this->assertStringNotContainsString('$this->apiKey', $rest);
        $this->assertStringNotContainsString('$this->secretCode', $rest);
        $this->assertStringNotContainsString('KHIPU_API_KEY', $rest);
        $this->assertStringNotContainsString('KHIPU_SECRETCODE', $rest);
        // Y en todo el módulo, ningún otro assign a Smarty lleva una credencial.
        foreach (preg_split('/->assign\(/', $module) as $i => $chunk) {
            if (0 === $i) {
                continue;
            }
            $call = substr($chunk, 0, strpos($chunk, ');'));
            $call = str_replace($allowed, '', $call);
            $this->assertStringNotContainsString('apiKey', $call);
            $this->assertStringNotContainsString('secretCode', $call);
        }
    }

    public function testLosCamposSonDeTipoPasswordSinAutocompletar()
    {
        $tpl = $this->source('views/templates/admin/config.tpl');
        foreach (array('apiKey' => 'data_apikey_display', 'secretCode' => 'data_secretcode_display') as $name => $var) {
            $this->assertMatches(
                '/<input type="password" name="' . $name . '"[^>]*autocomplete="new-password"[^>]*value="\{\$' . $var . "\\|escape:'htmlall':'UTF-8'\\}\"/s",
                $tpl
            );
        }
        $this->assertStringNotContainsString('$data_apiKey', $tpl);
        $this->assertStringNotContainsString('$data_secretcode|', $tpl);
        $this->assertStringNotContainsString('$data_secretcode}', $tpl);
        // El ID de cobrador sigue visible.
        $this->assertMatches('/<input type="text" id="merchantID"[^>]*name="merchantID"/', $tpl);
    }

    /**
     * Renderiza la plantilla real con Smarty (el de la tienda: PrestaShop trae
     * Smarty 4). Se busca en KHIPU_SMARTY_DIR (carpeta `libs` o la de Smarty) o
     * en la ruta de la tienda; sin Smarty se salta.
     */
    public function testElHtmlDelPanelNoTraeLaCredencialReal()
    {
        $smarty = $this->smarty();
        // Incluso si alguien volviera a asignar las variables viejas con el
        // valor real, la plantilla no las imprime.
        $smarty->assign(array(
            'post_url' => '/admin/index.php?controller=AdminModules&configure=khipupayment',
            'data_merchantid' => '12345',
            'data_apiKey' => self::KEY,
            'data_secretcode' => self::SECRET,
            'data_apikey_display' => KhipuCredentials::display(self::KEY),
            'data_secretcode_display' => KhipuCredentials::display(self::SECRET),
            'data_apikey_set' => true,
            'data_minutesTimeout' => 30,
            'data_refundOrderState' => '',
            'data_title' => 'Khipu',
            'data_description' => 'Paga con Khipu',
            'data_embedded' => true,
            'embedded_available' => true,
            'account_methods' => array(
                array('id' => 'SIMPLIFIED_TRANSFER', 'label' => 'Transferencia simplificada', 'checked' => true, 'is_new' => false),
            ),
            'account_methods_error' => false,
            'wallet' => array('configured' => true, 'enabled' => false, 'reachable' => true, 'balance' => null, 'currency' => '', 'add_funds_url' => ''),
            'wallet_balance_display' => '',
            'version' => '4.5.2',
            'api_version' => '3.0',
            'img_header' => 'https://tienda.example/modules/khipupayment/logo.png',
        ));
        $html = $smarty->fetch(dirname(__FILE__) . '/../views/templates/admin/config.tpl');

        $this->assertStringNotContainsString(self::KEY, $html);
        $this->assertStringNotContainsString(self::SECRET, $html);
        $this->assertMatches('/<input type="password" name="apiKey"[^>]*value="\*{6}"/s', $html);
        $this->assertMatches('/<input type="password" name="secretCode"[^>]*value="\*{6}"/s', $html);
        $this->assertMatches('/name="merchantID"\s+value="12345"/', $html);
        $this->assertSame(2, substr_count($html, 'autocomplete="new-password"'));

        // Sin credenciales guardadas: campos vacíos y el aviso de guardarlas.
        $smarty->assign(array('data_apikey_display' => '', 'data_secretcode_display' => '', 'data_apikey_set' => false, 'account_methods' => array()));
        $html = $smarty->fetch(dirname(__FILE__) . '/../views/templates/admin/config.tpl');
        $this->assertMatches('/name="apiKey"[^>]*value=""/s', $html);
        $this->assertStringContainsString('Guarda tus credenciales para ver los medios de pago disponibles.', $html);
        $this->assertStringNotContainsString(self::KEY, $html);
        $this->assertStringNotContainsString(self::SECRET, $html);
    }

    private function smarty()
    {
        $candidates = array();
        $dir = getenv('KHIPU_SMARTY_DIR');
        if ($dir) {
            $candidates[] = rtrim($dir, '/') . '/Smarty.class.php';
            $candidates[] = rtrim($dir, '/') . '/libs/Smarty.class.php';
        }
        $candidates[] = '/var/www/html/vendor/smarty/smarty/libs/Smarty.class.php';
        $file = null;
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                $file = $candidate;
                break;
            }
        }
        if (null === $file) {
            $this->markTestSkipped('Sin Smarty: define KHIPU_SMARTY_DIR con el Smarty de la tienda (vendor/smarty/smarty).');
        }
        require_once $file;

        $smarty = new Smarty();
        $tmp = sys_get_temp_dir() . '/khipu-smarty-' . getmypid();
        $smarty->setCompileDir($tmp . '/compile');
        $smarty->setCacheDir($tmp . '/cache');
        $smarty->error_reporting = E_ALL & ~E_NOTICE & ~E_WARNING;
        // {l s='…' mod='…'} de PrestaShop: devuelve el texto tal cual.
        $smarty->registerPlugin('function', 'l', function ($params) {
            return isset($params['s']) ? $params['s'] : '';
        });

        return $smarty;
    }
}
