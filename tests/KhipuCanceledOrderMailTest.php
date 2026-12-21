<?php

use PHPUnit\Framework\TestCase;

/**
 * Un pago confirmado que llega a un pedido ya cancelado deja la nota de
 * siempre y además un correo al email de la tienda, una sola vez. La
 * notificación depende de PrestaShop: su cableado se lee como texto.
 */
class KhipuCanceledOrderMailTest extends TestCase
{
    private function source($path)
    {
        $source = file_get_contents(dirname(__FILE__) . '/../' . $path);
        $this->assertNotFalse($source, $path);

        return $source;
    }

    // --- Contenido del correo ----------------------------------------------------

    public function testEnUnaTiendaEnEspanolElAsuntoVaEnEspanol()
    {
        $mail = KhipuEmbeddedRules::canceledOrderPaidMail('XKBKNABJK', 'abc123', 1000, 'CLP', 0, 'es');

        $this->assertSame('khipu_paid_canceled', $mail['template']);
        $this->assertSame('Khipu: el pedido XKBKNABJK estaba cancelado y recibió un pago', $mail['subject']);
        $this->assertSame(
            array('{order_reference}' => 'XKBKNABJK', '{payment_id}' => 'abc123', '{amount}' => '1000 CLP'),
            $mail['vars']
        );
    }

    public function testEnOtroIdiomaElAsuntoVaEnIngles()
    {
        $mail = KhipuEmbeddedRules::canceledOrderPaidMail('XKBKNABJK', 'abc123', 1000, 'CLP', 0, 'en');

        $this->assertSame('Khipu: order XKBKNABJK was canceled and received a payment', $mail['subject']);
        // Un idioma desconocido o vacío también cae al inglés.
        $this->assertStringStartsWith('Khipu: order', KhipuEmbeddedRules::canceledOrderPaidMail('R', 'p', 1, 'PEN', 2, '')['subject']);
        $this->assertStringStartsWith('Khipu: el pedido', KhipuEmbeddedRules::canceledOrderPaidMail('R', 'p', 1, 'PEN', 2, 'ES')['subject']);
    }

    public function testElMontoUsaLaPrecisionDeLaMoneda()
    {
        $mail = KhipuEmbeddedRules::canceledOrderPaidMail('R', 'p', '150.5', 'PEN', 2, 'es');

        $this->assertSame('150.50 PEN', $mail['vars']['{amount}']);
    }

    public function testLasVariablesVanEscapadasParaHtml()
    {
        $mail = KhipuEmbeddedRules::canceledOrderPaidMail('R<1>', 'a"b&c', 1, 'CLP', 0, 'es');

        $this->assertSame('R&lt;1&gt;', $mail['vars']['{order_reference}']);
        $this->assertSame('a&quot;b&amp;c', $mail['vars']['{payment_id}']);
    }

    // --- Plantillas --------------------------------------------------------------

    public function testHayPlantillaHtmlYTxtEnEspanolEInglesSinDatosDelComprador()
    {
        foreach (array('es', 'en') as $iso) {
            foreach (array('html', 'txt') as $ext) {
                $tpl = $this->source('mails/' . $iso . '/khipu_paid_canceled.' . $ext);
                foreach (array('{order_reference}', '{payment_id}', '{amount}') as $var) {
                    $this->assertStringContainsString($var, $tpl, $iso . '.' . $ext);
                }
                foreach (array('{firstname}', '{lastname}', '{email}', 'customer') as $buyer) {
                    $this->assertStringNotContainsString($buyer, $tpl, $iso . '.' . $ext);
                }
            }
            $this->source('mails/' . $iso . '/index.php');
        }
        $this->source('mails/index.php');
    }

    // --- Cableado en la notificación --------------------------------------------

    public function testElCorreoSaleDespuesDeGuardarLaNotaYSoloEsaVez()
    {
        $source = $this->source('KhipuPostBack.php');
        $start = strpos($source, 'private function keepCanceledOrder(');
        $end = strpos($source, 'private function hasNote(');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $body = substr($source, $start, $end - $start);

        $alreadyNoted = strpos($body, "if (\$this->hasNote(\$order, \$note)) {\n            return array(200, 'Order already canceled, payment noted');");
        $noteMissing = strpos($body, 'if (!$this->hasNote($order, $note)) {');
        $mail = strpos($body, '$this->mailCanceledOrderPaid(');
        $this->assertNotFalse($alreadyNoted, 'una notificación repetida vuelve antes del correo');
        $this->assertNotFalse($noteMissing);
        $this->assertNotFalse($mail);
        $this->assertLessThan($mail, $alreadyNoted);
        $this->assertLessThan($mail, $noteMissing);
        $this->assertSame(1, substr_count($body, '$this->mailCanceledOrderPaid('));
        // El correo va antes del log: si el log falla, el correo ya salió.
        $log = strpos($body, "'Khipu: llegó el pago confirmado del cobro '");
        $this->assertNotFalse($log);
        $this->assertLessThan($log, $mail);
    }

    public function testUnFalloDelCorreoSoloQuedaEnElLog()
    {
        $source = $this->source('KhipuPostBack.php');
        $start = strpos($source, 'private function mailCanceledOrderPaid(');
        $this->assertNotFalse($start);
        $body = substr($source, $start, 2600);

        $this->assertStringContainsString("Configuration::get('PS_SHOP_EMAIL', null, null, \$idShop)", $body);
        $this->assertStringContainsString('KhipuEmbeddedRules::canceledOrderPaidMail(', $body);
        $this->assertStringContainsString("_PS_MODULE_DIR_ . \$module->name . '/mails/'", $body);
        $this->assertStringContainsString('} catch (Throwable $e) {', $body);
        $this->assertStringContainsString('PrestaShopLogger::addLog(', $body);
        $this->assertStringNotContainsString('http_response_code', $body);
        $this->assertStringNotContainsString('customer', $body);
    }
}
