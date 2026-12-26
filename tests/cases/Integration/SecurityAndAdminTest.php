<?php

namespace Rhymix\Modules\Hotopay\Tests\Cases\Integration;

use Rhymix\Modules\Hotopay\Services\OrderService;
use Rhymix\Modules\Hotopay\Services\PaymentService;
use Rhymix\Modules\Hotopay\Services\PurchaseStateService;
use Rhymix\Modules\Hotopay\Tests\Lib\Fixture;
use Rhymix\Modules\Hotopay\Tests\Lib\License;
use Rhymix\Modules\Hotopay\Tests\Lib\MockPgServer;
use Rhymix\Modules\Hotopay\Tests\Lib\Pg;
use Rhymix\Modules\Hotopay\Tests\Lib\Runtime;
use Rhymix\Modules\Hotopay\Tests\Lib\TestCase;

/**
 * 판매자 게시판, 파일 업로드, 관리자 액션의 권한과 화면 출력
 *
 * Copyright (c) Waterticket
 */
class SecurityAndAdminTest extends TestCase
{
    /** 태그, 속성, 스크립트 문자열을 모두 벗어나려고 시도하는 값. 함수 이름으로 화면에서 찾는다. */
    private const XSS = 'A&B"\'></script></title></textarea><img src=x onerror=hpxss(1)><a href="javascript:hpxss(2)">';

    /** 이름(40자)과 빌링키의 별칭(50자)에 넣을 짧은 값 */
    private const XSS_NAME = '&\'"><img src=x onerror=hpxss(5)>';

    // ---- 판매자 게시판 ----

    /** 게시판에 글을 쓴 것처럼 트리거를 호출한다. */
    private static function _document(string $method, object $board, int $documentSrl, int $memberSrl, array $vars): void
    {
        Fixture::actAs($memberSrl);
        \HotopayController::getInstance()->$method((object)($vars + [
            'mid' => $board->mid, 'module_srl' => $board->module_srl, 'document_srl' => $documentSrl, 'title' => '판매 글', 'sub_title' => '설명',
            'sale_option' => [['title' => '새 옵션', 'price' => '1,000원', 'stock' => 5]],
        ]));
    }

    private static function _productOf(int $documentSrl): ?object
    {
        return Fixture::query('SELECT * FROM `hotopay_product` WHERE document_srl = ?', [$documentSrl])[0] ?? null;
    }

    private static function _optionsOf(int $productSrl): array
    {
        return Fixture::query('SELECT * FROM `hotopay_product_option` WHERE product_srl = ? ORDER BY option_srl', [$productSrl]);
    }

    /** C1: 판매자가 요청에 다른 상품의 번호를 넣어 가격이나 옵션을 바꾸는 공격 */
    public function testSellerCannotHijackAnotherProduct(): void
    {
        $board = Fixture::board();
        Fixture::setConfig(['board_module_srl' => [$board->module_srl]]);
        $victim = Fixture::product(['member_srl' => Fixture::member(), 'product_name' => '피해 상품', 'document_srl' => $victimDocument = getNextSequence()]);
        $victimOption = Fixture::option($victim, ['price' => 50000]);
        $snapshot = fn() => json_encode([Fixture::query('SELECT * FROM `hotopay_product` WHERE product_srl = ?', [$victim]), self::_optionsOf($victim)]);
        $before = $snapshot();

        $attacker = Fixture::member();
        $document = getNextSequence();
        $forged = [
            'product_srl' => $victim, 'hotopay_product_srl' => $victim, 'member_srl' => 4, 'market_srl' => 9, 'product_buyer_group' => 1,
            'product_pic_org_srl' => 1, 'product_pic_org_src' => 'https://evil.example.com/x.png',
            'sale_option' => [['option_srl' => $victimOption, 'title' => '탈취', 'price' => '10', 'stock' => 5]],
        ];
        self::_document('triggerAfterInsertDocument', $board, $document, $attacker, $forged);
        $product = self::_productOf($document);
        self::assertTrue($product && (int)$product->product_srl !== $victim, '새 상품 번호를 발급한다');
        self::assertSame([$attacker, 0, 0, 0], [(int)$product->member_srl, (int)$product->market_srl, (int)$product->product_buyer_group, (int)$product->product_pic_srl], '판매자가 지정할 수 없는 값');
        self::assertNotContains('evil.example.com', $product->product_pic_src);
        self::assertTrue((int)self::_optionsOf((int)$product->product_srl)[0]->option_srl !== $victimOption);

        // 자기 글을 수정하면서 다른 상품의 번호나 옵션을 넣은 경우
        self::_document('triggerAfterUpdateDocument', $board, $document, $attacker, $forged);
        // 다른 회원의 글 번호로 수정한 경우
        self::_document('triggerAfterUpdateDocument', $board, $victimDocument, $attacker, []);
        self::assertSame($before, $snapshot(), '다른 판매자의 상품은 바뀌지 않는다');
    }

    public function testSellerCanUpdateOwnProduct(): void
    {
        $board = Fixture::board();
        Fixture::setConfig(['board_module_srl' => [$board->module_srl]]);
        $seller = Fixture::member();
        $document = getNextSequence();
        self::_document('triggerAfterInsertDocument', $board, $document, $seller, []);
        $product = self::_productOf($document);
        $option = self::_optionsOf((int)$product->product_srl)[0];
        self::assertSame(['판매 글', 1000, 5], [$product->product_name, (int)$option->price, (int)$option->stock], '쉼표와 단위가 있는 가격');

        self::_document('triggerAfterUpdateDocument', $board, $document, $seller, ['title' => '수정한 글', 'sale_option' => [
            ['option_srl' => $option->option_srl, 'title' => '바꾼 옵션', 'price' => '2000', 'stock' => 1], ['title' => '추가', 'price' => '3000', 'stock' => 2],
        ]]);
        self::assertSame(['수정한 글', ['바꾼 옵션', '추가'], [2000, 3000]], [self::_productOf($document)->product_name, array_column(self::_optionsOf((int)$product->product_srl), 'title'), array_map('intval', array_column(self::_optionsOf((int)$product->product_srl), 'price'))]);

        $other = Fixture::board();
        self::_document('triggerAfterInsertDocument', $other, $unregistered = getNextSequence(), $seller, []);
        self::assertSame(null, self::_productOf($unregistered), '판매 게시판이 아닌 곳의 글은 상품으로 등록하지 않는다');
    }

    /** H6: 다른 사람의 파일 번호를 상품 이미지로 연결한 뒤 상품을 수정하면 그 파일이 삭제되는 공격 */
    public function testSellerCannotDeleteForeignFile(): void
    {
        $owner = Fixture::member();
        $upload = self::_upload($owner, self::_png(), 'a.png');
        self::assertSame(['', true], [$upload->error, $upload->result->ok]);
        $file = (int)self::_lastProduct($owner)->product_pic_srl;
        $exists = fn() => \FileModel::getFile($file) !== null && count(Fixture::query('SELECT file_srl FROM `files` WHERE file_srl = ?', [$file])) === 1;
        self::assertTrue($exists());

        $target = (int)self::_lastProduct($owner)->product_srl;
        $attacker = Fixture::member();
        $product = Fixture::product(['member_srl' => $attacker, 'product_pic_srl' => $file]);
        $vars = ['product_srl' => $product, 'product_name' => 'x', 'product_des' => '', 'product_sale_price' => 1000, 'product_original_price' => 1000, 'remove_img' => 'Y',
            'product_pic_org_srl' => $file, 'product_pic_org_src' => 'x', 'sale_option' => [['title' => 'x', 'price' => 1, 'stock' => 1, 'billing_period_date' => 30, 'extra_vars' => null]]];
        Fixture::actAs($attacker);
        self::assertOk(\HotopayAdminController::getInstance()->procHotopayAdminModifyProduct((object)$vars, true));
        self::assertTrue($exists(), '다른 상품에 첨부된 파일은 지우지 않는다');
        self::assertError(\HotopayAdminController::getInstance()->procHotopayAdminModifyProduct((object)(['product_srl' => $target] + $vars), true), 'msg_not_permitted');

        $foreignOption = Fixture::option($target);
        $vars['sale_option'][0]['option_srl'] = $foreignOption;
        self::assertError(\HotopayAdminController::getInstance()->procHotopayAdminModifyProduct((object)$vars, true), 'msg_invalid_request', '다른 상품의 옵션 번호');
    }

    // ---- 이미지 업로드 ----

    private static function _png(): string
    {
        ob_start();
        imagepng(imagecreatetruecolor(8, 8));
        return ob_get_clean();
    }

    private static function _lastProduct(int $memberSrl): object
    {
        return Fixture::query('SELECT * FROM `hotopay_product` WHERE member_srl = ? ORDER BY product_srl DESC LIMIT 1', [$memberSrl])[0];
    }

    /** 실제 HTTP 업로드로 상품을 등록한다. is_uploaded_file()은 웹 서버가 받은 파일만 통과시킨다. */
    private static function _upload(int $memberSrl, string $content, string $name): object
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $server = proc_open([...Runtime::phpCommand(), '-S', '127.0.0.1:' . $port, dirname(__DIR__, 2) . '/lib/worker.php'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', Runtime::path('worker.log'), 'a']], $pipes);
        try
        {
            for ($i = 0; $i < 100 && !($connection = @fsockopen('127.0.0.1', $port)); $i++)
            {
                usleep(50000);
            }
            $connection && fclose($connection);

            $job = ['action' => 'insertProduct', 'config' => (array)Fixture::config(), 'member_srl' => $memberSrl, 'session' => [], 'vars' => [
                'product_name' => Fixture::PREFIX . ' 업로드', 'product_des' => '', 'product_sale_price' => 1000, 'product_original_price' => 1000, 'product_buyer_group' => 0,
                'sale_option' => [['title' => 'x', 'price' => 1000, 'stock' => 1, 'billing_period_date' => 30, 'extra_vars' => null]],
            ]];
            file_put_contents(Runtime::path('upload.tmp'), $content);
            $ch = curl_init('http://127.0.0.1:' . $port . '/');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 30, CURLOPT_POSTFIELDS => [
                'job' => base64_encode(serialize($job)), 'product_pic' => new \CURLFile(Runtime::path('upload.tmp'), 'image/png', $name),
            ]]);
            $output = curl_exec($ch);
        }
        finally
        {
            proc_terminate($server, 9);
            proc_close($server);
        }
        if (!preg_match('/^HP_WORKER_RESULT:(.+)$/m', (string)$output, $matches))
        {
            throw new \RuntimeException('업로드 응답이 없습니다: ' . substr((string)$output, 0, 500));
        }
        $result = json_decode($matches[1]);
        array_map([\Rhymix\Modules\Hotopay\Tests\Lib\Runner::class, 'fail'], $result->failures);
        return $result;
    }

    /** M1: 확장자나 Content-Type만 이미지인 파일 */
    public function testImageUploadValidation(): void
    {
        $seller = Fixture::member();
        $count = fn() => (int)Fixture::query('SELECT COUNT(*) AS cnt FROM `hotopay_product` WHERE member_srl = ?', [$seller])[0]->cnt;

        $result = self::_upload($seller, self::_png(), 'photo.png');
        self::assertSame(['', true, 1], [$result->error, $result->result->ok, $count()], '진짜 PNG');
        $product = self::_lastProduct($seller);
        $file = \FileModel::getFile((int)$product->product_pic_srl);
        self::assertSame([(int)$product->product_srl, 'Y'], [(int)($file->upload_target_srl ?? 0), $file->isvalid ?? null], '상품에 첨부한 파일');

        foreach (['가짜 PNG' => ['<?php echo 1;', 'shell.png'], 'PHP 파일' => ['<?php echo 1;', 'shell.php'], 'SVG' => ['<svg xmlns="http://www.w3.org/2000/svg" onload="hpxss()"/>', 'x.svg'], '헤더만 PNG' => ["\x89PNG\r\n\x1a\n<?php", 'x.png'], '빈 파일' => ['', 'x.png']] as $name => [$content, $fileName])
        {
            $result = self::_upload($seller, $content, $fileName);
            self::assertSame(['', false, 'file ext error'], [$result->error, $result->result->ok, $result->result->message], $name);
        }
        self::assertSame(1, $count(), '거부된 상품은 등록하지 않는다');

        // 파일을 올리지 않고 요청 변수로 서버의 파일 경로를 지정한 경우
        Fixture::actAs($seller);
        $forged = (object)['product_name' => 'x', 'product_des' => '', 'product_sale_price' => 1000, 'product_original_price' => 1000, 'product_buyer_group' => 0, 'sale_option' => [],
            'product_pic' => ['name' => 'x.png', 'tmp_name' => \RX_BASEDIR . 'files/config/config.php', 'size' => 1, 'error' => 0, 'type' => 'image/png']];
        self::assertError(\HotopayAdminController::getInstance()->procHotopayAdminInsertProduct($forged, true), 'file ext error');
    }

    // ---- 액션 권한 ----

    /** H3: 상태를 바꾸는 액션은 GET 링크나 다른 사이트의 폼으로 실행할 수 없어야 한다. */
    public function testActionMetadata(): void
    {
        $actions = (array)\ModuleModel::getModuleActionXml('hotopay')->action;
        $webhooks = ['procHotopayTossPaymentsCallback', 'procHotopayTossPaymentsCallbackStatusChanged', 'procHotopayIamportCallback', 'procHotopayPaypleCallback'];
        foreach (['procHotopayAdminPurchaseStatusChange', 'procHotopayAdminDeleteProduct'] as $name)
        {
            self::assertTrue(isset($actions[$name]), $name);
        }
        foreach ($actions as $name => $action)
        {
            if (strpos($name, 'proc') !== 0)
            {
                continue;
            }
            if ($name === 'procHotopayPayStatus')
            {
                self::assertSame(['GET|POST', 'false'], [$action->method, $action->check_csrf], '결제창에서 돌아오는 요청');
                continue;
            }
            self::assertSame(['POST', in_array($name, $webhooks, true) ? 'false' : 'true'], [$action->method, $action->check_csrf], $name);
        }
        self::assertSame([], array_diff($webhooks, array_keys($actions)));
    }

    // ---- 설정과 빌링키 ----

    /** 화면에는 비밀 키를 표시하지 않으므로, 빈 값으로 저장해도 기존 키를 유지해야 한다. */
    public function testSecretsSurviveEmptySubmit(): void
    {
        $secrets = ['toss_payments_secret_key', 'toss_payments_billing_secret_key', 'paypal_secret_key', 'kakaopay_admin_key', 'kakaopay_cid_secret_key', 'iamport_rest_api_secret', 'payple_cust_key', 'payple_refund_key'];
        $public = ['toss_payments_client_key', 'toss_payments_install_month', 'toss_payments_max_install_month', 'toss_payments_billing_client_key', 'paypal_client_key', 'kakaopay_cid_key', 'kakaopay_install_month',
            'iamport_mid', 'iamport_rest_api_key', 'inicis_mid', 'inicis_list', 'payple_list', 'payple_cst_id', 'payple_referer_domain', 'payple_purchase_type', 'payple_billing_payments_list', 'n_account_string'];
        self::_checkSecrets('procHotopayAdminInsertPaymentGatewayConfig', $secrets, array_fill_keys($public, 'changed'));

        $public = ['shop_name', 'purchase_term_url', 'cart_item_limit', 'min_product_price', 'associate_group_srl', 'regular_group_srl', 'purchase_expire_seconds', 'hotopay_license_key', 'hotopay_currency_renew_api_type', 'hotopay_billingkey_encryption', 'hotopay_aws_kms_arn'];
        self::_checkSecrets('procHotopayAdminInsertConfig', ['fixer_io_api_key', 'exchangeratehost_api_key'], ['board_module_srl' => [], 'purchase_reward_point_percent' => 5] + array_fill_keys($public, 'changed'));
    }

    private static function _checkSecrets(string $action, array $secrets, array $public): void
    {
        $saved = array_combine($secrets, array_map(fn($name) => 'SAVED_' . $name, $secrets));
        foreach ([[array_fill_keys($secrets, ''), $saved], [[], $saved], [array_fill_keys($secrets, 'NEW'), array_fill_keys($secrets, 'NEW')]] as [$submitted, $expected])
        {
            Fixture::setConfig($saved);
            Fixture::actAs(Fixture::adminSrl());
            Fixture::request($submitted + $public);
            self::assertSame(null, \HotopayAdminController::getInstance()->$action());
            $config = (array)Fixture::config();
            self::assertSame($expected, array_intersect_key(array_replace($saved, $config), $saved), $action);
        }
        self::assertSame('changed', $config[array_key_last($public)], '나머지 설정은 저장한다');
    }

    public function testAdminBillingKeysAreEncrypted(): void
    {
        $member = Fixture::member();
        $model = \HotopayModel::getInstance();
        $call = function (string $action, array $vars) {
            Fixture::actAs(Fixture::adminSrl());
            Fixture::request($vars);
            \HotopayAdminController::getInstance()->$action();
        };
        $call('procHotopayAdminInsertBillingKey', ['key_idx' => getNextSequence(), 'member_srl' => $member, 'pg' => 'toss', 'type' => 'billing', 'key' => 'PLAINKEY', 'key_hash' => 'CARDHASH', 'payment_type' => 'card', 'alias' => '카드', 'number' => '1234', 'regdate' => time()]);
        $key = Fixture::billingKeysOf($member)[0];
        self::assertSame([true, 'PLAINKEY', 'CARDHASH'], [strpos($key->key, 'sodium:') === 0, $model->decryptKey($key->key), $key->key_hash]);

        // 토스의 key_hash는 카드번호로 만들므로, 키를 바꾸거나 다른 값만 고쳐도 유지해야 한다.
        $call('procHotopayAdminUpdateBillingKey', ['key_idx' => $key->key_idx, 'member_srl' => $member, 'pg' => 'toss', 'type' => '', 'key' => 'SECONDKEY', 'key_hash' => '', 'payment_type' => '', 'alias' => '', 'number' => '', 'regdate' => '']);
        $updated = Fixture::billingKeysOf($member)[0];
        self::assertSame([true, 'SECONDKEY', 'CARDHASH', '카드'], [strpos($updated->key, 'sodium:') === 0, $model->decryptKey($updated->key), $updated->key_hash, $updated->alias]);
        $call('procHotopayAdminUpdateBillingKey', ['key_idx' => $key->key_idx, 'member_srl' => '', 'pg' => '', 'type' => '', 'key' => '', 'key_hash' => '', 'payment_type' => '', 'alias' => '새 별칭', 'number' => '', 'regdate' => '']);
        self::assertSame([$updated->key, '새 별칭'], [Fixture::billingKeysOf($member)[0]->key, Fixture::billingKeysOf($member)[0]->alias], '키를 입력하지 않으면 저장된 키를 유지한다');

        // 평문으로 저장된 형식을 그대로 입력해도 암호화한다. 페이플의 key_hash는 키로 만들므로 다시 계산한다.
        $payple = Fixture::billingKey($member, ['pg' => 'payple', 'key' => 'OLD']);
        $call('procHotopayAdminUpdateBillingKey', ['key_idx' => $payple, 'member_srl' => '', 'pg' => '', 'type' => '', 'key' => 'none:PAYERID', 'key_hash' => '', 'payment_type' => '', 'alias' => '', 'number' => '', 'regdate' => '']);
        $row = Fixture::query('SELECT * FROM `hotopay_billing_key` WHERE key_idx = ?', [$payple])[0];
        self::assertSame([true, 'PAYERID', strtoupper(hash('sha256', $member . 'PAYERID'))], [strpos($row->key, 'sodium:') === 0, $model->decryptKey($row->key), $row->key_hash]);
    }

    // ---- 화면 ----

    private static function _render(string $class, string $action, array $vars, int $memberSrl): string
    {
        Fixture::actAs($memberSrl);
        Fixture::request($vars + ['act' => $action], 'GET');
        \Context::set('XE_VALIDATOR_MESSAGE', '');
        $module = $class::getInstance();
        $module->module_info = (object)['skin' => 'default'];
        $module->init();
        $output = $module->$action();
        self::assertTrue(!$output instanceof \BaseObject || $output->toBool(), $action . ' 실행');
        return self::_compile($module);
    }

    private static function _compile(object $module): string
    {
        return (new \Rhymix\Framework\Template($module->getTemplatePath(), $module->getTemplateFile()))->compile();
    }

    private static function _assertSafe(string $html, string $name): void
    {
        self::assertTrue(strlen($html) > 200, $name . ' 화면이 비어 있음');
        self::assertNotContains('&amp;amp;', $html, $name . ' 이중 이스케이프');
        foreach (['SECRETVALUE', 'BILLINGSECRET', 'CIDSECRET', 'REFUNDSECRET', 'FULLBILLINGKEY'] as $secret)
        {
            self::assertNotContains($secret, $html, $name . ' 비밀 값 노출');
        }

        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR);
        $found = [];
        foreach ((new \DOMXPath($document))->query('//*') as $element)
        {
            if ($element->tagName === 'img' && $element->getAttribute('src') === 'x')
            {
                $found[] = '삽입된 태그';
            }
            foreach ($element->attributes as $attribute)
            {
                $isCode = strpos(strtolower($attribute->name), 'on') === 0 || (in_array($attribute->name, ['href', 'src', 'action']) && preg_match('/^\s*javascript:/i', $attribute->value));
                if ($isCode && strpos(self::_stripStrings($attribute->value), 'hpxss') !== false)
                {
                    $found[] = "{$element->tagName}[{$attribute->name}]";
                }
            }
            if ($element->tagName === 'script' && strpos(self::_stripStrings($element->textContent), 'hpxss') !== false)
            {
                $found[] = '스크립트 문자열 탈출';
            }
        }
        self::assertSame([], $found, $name . ' XSS');
    }

    /** 자바스크립트의 문자열 리터럴을 지운다. 문자열 안에 갇힌 값은 실행되지 않는다. */
    private static function _stripStrings(string $script): string
    {
        return preg_replace('/"(?:[^"\\\\\n]|\\\\.)*"|\'(?:[^\'\\\\\n]|\\\\.)*\'|`(?:[^`\\\\]|\\\\.)*`/s', '""', $script);
    }

    /** 검사 함수가 실제로 취약한 화면을 찾아내는지 먼저 확인한다. */
    public function testXssDetector(): void
    {
        self::assertContains('hpxss', self::_stripStrings('var a = "x"; hpxss(1);'));
        self::assertNotContains('hpxss', self::_stripStrings('var a = "x\\" hpxss(1)", b = \'hpxss\';'));
    }

    /** 모든 값이 공격 문자열인 상품, 주문, 회원 */
    private static function _hostilePurchase(array $values = []): array
    {
        $member = Fixture::member(5000, ['nick_name' => self::XSS_NAME, 'user_name' => self::XSS_NAME]);
        $product = Fixture::product(['product_name' => self::XSS, 'product_des' => self::XSS, 'product_pic_src' => self::XSS]);
        $option = Fixture::option($product, ['title' => self::XSS, 'description' => self::XSS]);
        $purchase = Fixture::purchase($member, $values + ['title' => self::XSS, 'receipt_url' => 'javascript:hpxss(3)', 'pay_data' => json_encode(['message' => self::XSS, 'nested' => ['a' => self::XSS]])], [[$product, $option, 1, 1000]]);
        Fixture::purchaseExtraInfo((int)$purchase->purchase_srl, '"><img src=x onerror=hpxss()>', self::XSS);
        return [$member, $product, $purchase];
    }

    public function testAdminPagesEscapeOutput(): void
    {
        Fixture::setConfig(['shop_name' => self::XSS, 'n_account_string' => self::XSS, 'purchase_term_url' => 'javascript:hpxss(4)', 'toss_payments_client_key' => self::XSS, 'fixer_io_api_key' => 'fixer-SECRETVALUE', 'exchangeratehost_api_key' => 'rate-SECRETVALUE']);
        [$member, , $purchase] = self::_hostilePurchase(['pay_status' => 'DONE']);
        $unknown = Fixture::purchase($member, ['title' => self::XSS, 'pay_status' => 'PENDING', 'pay_data' => '{"approval_unknown":true}']);
        $keyIdx = Fixture::billingKey($member, ['key' => 'FULLBILLINGKEY', 'alias' => self::XSS_NAME, 'number' => self::XSS_NAME]);
        $encrypted = Fixture::billingKeysOf($member)[0]->key;

        foreach ([
            ['dispHotopayAdminPurchaseData', ['purchase_srl' => $purchase->purchase_srl], true],
            ['dispHotopayAdminPurchaseList', ['search_target' => 'member_srl', 'search_keyword' => (string)$member], true],
            ['dispHotopayAdminProductList', [], true],
            ['dispHotopayAdminPaymentGatewayConfig', [], true],
            ['dispHotopayAdminConfig', [], true],
            ['dispHotopayAdminUpdateBillingKey', ['key_idx' => $keyIdx], true],
            ['dispHotopayAdminDeleteBillingKey', ['key_idx' => $keyIdx], true],
        ] as [$action, $vars, $isReflected])
        {
            $html = self::_render('HotopayAdminView', $action, $vars, Fixture::adminSrl());
            self::_assertSafe($html, $action);
            self::assertSame($isReflected, strpos($html, 'hpxss') !== false, $action . '에 공격 문자열이 표시되어야 검증에 의미가 있다');
            self::assertNotContains($encrypted, $html, $action . ' 암호화된 빌링키 전체');
        }

        $html = self::_render('HotopayAdminView', 'dispHotopayAdminPurchaseList', ['search_target' => 'member_srl', 'search_keyword' => (string)$member], Fixture::adminSrl());
        self::assertContains('CANCEL_UNPAID', $html, '승인 결과를 알 수 없는 주문의 취소 버튼');
        self::assertContains(Pg::orderId($unknown), $html);
        // 검색어도 화면에 다시 표시된다.
        self::_assertSafe(self::_render('HotopayAdminView', 'dispHotopayAdminPurchaseList', ['search_target' => 'nick_name', 'search_keyword' => self::XSS], Fixture::adminSrl()), '검색어');
    }

    public function testAdminSearch(): void
    {
        $member = Fixture::member();
        $purchase = Fixture::purchase($member);
        $search = function (string $target, string $keyword): array {
            self::_render('HotopayAdminView', 'dispHotopayAdminPurchaseList', ['search_target' => $target, 'search_keyword' => $keyword], Fixture::adminSrl());
            return array_map(fn($row) => (int)$row->purchase_srl, array_values(\Context::get('purchase_list')));
        };
        foreach (['user_id', 'nick_name', 'user_name', 'email_address', 'phone_number'] as $target)
        {
            self::assertSame([], $search($target, 'hptest_no_such_member'), $target . ' 검색 결과가 없으면 전체 목록 대신 빈 목록을 표시한다');
        }
        self::assertSame([], $search('member_srl', 'abc'));
        self::assertSame([], $search('purchase_srl', "' OR 1=1"));
        self::assertSame([(int)$purchase->purchase_srl], $search('member_srl', (string)$member));
        self::assertSame([(int)$purchase->purchase_srl], $search('purchase_srl', Pg::orderId($purchase)));
        self::assertSame([(int)$purchase->purchase_srl], $search('purchase_srl', 'HT-' . $purchase->purchase_srl));
        $uuid = \Rhymix\Framework\Security::getRandomUUID();
        self::assertSame([], $search('purchase_srl', $uuid));
        Fixture::update('hotopay_purchase', 'purchase_srl', (int)$purchase->purchase_srl, ['pg_order_id' => $uuid]);
        self::assertSame([(int)$purchase->purchase_srl], $search('purchase_srl', ' ' . strtoupper($uuid) . ' '), 'PG사 콘솔의 주문번호');
        self::assertSame([(int)$purchase->purchase_srl], $search('user_id', \MemberModel::getMemberInfoByMemberSrl($member)->user_id));
    }

    public function testOrderPagesEscapeOutput(): void
    {
        $config = ['shop_name' => self::XSS, 'n_account_string' => '테스트은행 1234'];
        Fixture::setConfig($config);
        [$member, $product] = self::_hostilePurchase();
        Fixture::extraInfo($product, 'hptest_info', ['title' => self::XSS, 'placeholder' => self::XSS]);
        Fixture::billingKey($member, ['type' => 'password', 'pg' => 'payple', 'key' => 'FULLBILLINGKEY', 'alias' => self::XSS_NAME, 'number' => self::XSS_NAME]);
        $html = self::_render('HotopayView', 'dispHotopayOrderPage', ['product_id' => $product], $member);
        self::_assertSafe($html, '주문 화면');
        self::assertContains('hpxss', $html);
    }

    /** 결제 완료 화면은 PG마다 다른 응답을 표시하므로, 실제로 승인한 결과를 렌더링한다. */
    public function testOrderResultPages(): void
    {
        Fixture::setConfig(['shop_name' => self::XSS]);
        Pg::onPaypalToken();
        $member = Fixture::member(0, ['nick_name' => self::XSS_NAME, 'user_name' => self::XSS_NAME]);
        foreach ([
            ['toss', 'card', [], function ($purchase) {
                MockPgServer::on('POST', Pg::TOSS . 'pay_' . $purchase->purchase_srl, 200, Pg::tossPayment($purchase, ['orderName' => self::XSS, 'method' => self::XSS, 'card' => ['company' => self::XSS, 'number' => self::XSS], 'receipt' => ['url' => 'javascript:hpxss(6)']]));
                return Pg::tossVars($purchase);
            }],
            ['toss', 'v_account', [], function ($purchase) {
                MockPgServer::on('POST', Pg::TOSS . 'pay_' . $purchase->purchase_srl, 200, Pg::tossPayment($purchase, ['status' => 'WAITING_FOR_DEPOSIT', 'orderName' => self::XSS, 'virtualAccount' => ['bank' => self::XSS, 'bankCode' => self::XSS, 'accountNumber' => self::XSS, 'customerName' => self::XSS, 'dueDate' => self::XSS]]));
                return Pg::tossVars($purchase);
            }],
            ['tossbill', 'card', ['is_billing' => 'Y'], function ($purchase) use ($member) {
                $_SESSION['hotopay_billing_key'] = (object)['key_idx' => $keyIdx = Fixture::billingKey($member)];
                Pg::onTossBilling('BILLINGKEY' . $keyIdx, 1000, 'bp1', ['orderName' => self::XSS]);
                return Pg::vars($purchase, 'tossbill');
            }],
            ['paypal', 'paypal', ['pay_data' => json_encode(['id' => 'ORDER1'])], function ($purchase) {
                MockPgServer::on('GET', Pg::PAYPAL . 'ORDER1', 200, Pg::paypalOrder($purchase));
                MockPgServer::on('POST', Pg::PAYPAL . 'ORDER1/capture', 201, Pg::paypalCapture($purchase));
                return Pg::vars($purchase, 'paypal', ['token' => 'ORDER1', 'PayerID' => 'P1']);
            }],
            ['kakaopay', 'kakaopay', ['pay_data' => Pg::kakaoPayData()], function ($purchase) {
                MockPgServer::on('POST', Pg::KAKAO . 'approve', 200, Pg::kakaoPayment($purchase, ['item_name' => self::XSS]));
                return Pg::vars($purchase, 'kakaopay', ['pg_token' => 'T']);
            }],
            ['inicis', 'inic_card', [], function ($purchase) {
                Pg::onIamport($purchase, ['name' => self::XSS, 'card_name' => self::XSS]);
                return Pg::iamportVars($purchase);
            }],
            ['payple', 'paypl_card', ['pay_data' => Pg::payplePayData()], function ($purchase) {
                MockPgServer::on('POST', Pg::PAYPLE . 'PayCardConfirmAct.php', 200, Pg::payplePayment($purchase, ['PCD_PAY_GOODS' => self::XSS, 'PCD_PAY_CARDNAME' => self::XSS]));
                return Pg::paypleVars($purchase);
            }],
            ['n_account', 'n_account', ['pay_data' => json_encode(['depositor_name' => self::XSS])], fn($purchase) => Pg::vars($purchase, 'n_account')],
            ['point', 'point', ['product_purchase_price' => 0, 'used_point' => 1000], fn($purchase) => Pg::vars($purchase, 'point')],
        ] as [$code, $method, $values, $prepare])
        {
            $product = Fixture::product(['product_name' => self::XSS, 'is_billing' => $values['is_billing'] ?? 'N']);
            $purchase = Fixture::purchase($member, $values + ['pay_method' => $method, 'title' => self::XSS], [[$product, Fixture::option($product), 1, 1000]]);
            $vars = $prepare($purchase);
            self::assertOk((new PaymentService())->processPayStatus($vars, Fixture::actAs($member), Fixture::config()), $method);
            $html = self::_render('HotopayView', 'dispHotopayOrderResult', ['order_id' => Pg::orderId($purchase)], $member);
            self::assertSame('order_success', preg_replace('/\.html$/', '', \HotopayView::getInstance()->getTemplateFile()), $code . ' ' . $method);
            self::_assertSafe($html, "결제 완료 화면 {$code} {$method}");
        }

        // 결제창이 돌려준 오류 문구
        $purchase = Fixture::purchase($member);
        self::assertOk((new PaymentService())->processPayStatus(Pg::vars($purchase, 'toss', ['pay_status' => 'fail', 'code' => self::XSS, 'message' => self::XSS]), Fixture::actAs($member), Fixture::config()));
        $html = self::_render('HotopayView', 'dispHotopayOrderResult', ['order_id' => Pg::orderId($purchase)], $member);
        self::_assertSafe($html, '결제 실패 화면');
        self::assertContains('hpxss', $html);
    }

    public function testPayProcessEscapesOutput(): void
    {
        Fixture::setConfig(['shop_name' => self::XSS]);
        $member = Fixture::member(0, ['nick_name' => self::XSS_NAME, 'user_name' => self::XSS_NAME]);
        $payData = ['toss' => '{}', 'paypal' => ['id' => 'O1', 'links' => ['approve' => ['href' => 'https://paypal.test/?a=1&b=2']]], 'payple' => ['AuthKey' => self::XSS, 'return_url' => self::XSS, 'custKey' => 'enc', 'cst_id' => 'enc']];
        foreach (['card', 'v_account', 'paypal', 'kakaopay', 'inic_card', 'paypl_card', 'paypl_transfer', 'n_account', 'point'] as $method)
        {
            $payDataOf = [
                'kakaopay' => Pg::kakaoPayData(),
                'paypal' => json_encode($payData['paypal']),
                'paypl_card' => json_encode($payData['payple']),
                'paypl_transfer' => json_encode($payData['payple']),
                'n_account' => json_encode(['depositor_name' => self::XSS]),
            ][$method] ?? '{}';
            $purchase = Fixture::purchase($member, ['pay_method' => $method, 'title' => self::XSS, 'products' => json_encode(['t' => self::XSS, 'opt' => []]), 'pay_data' => $payDataOf]);
            Fixture::actAs($member);
            Fixture::request(['order_id' => (int)$purchase->purchase_srl], 'GET');
            $controller = \HotopayController::getInstance();
            // 실제 요청에서는 ModuleHandler가 스킨 경로를 정한다.
            $controller->setTemplatePath(dirname(__DIR__, 3) . '/skins/default');
            \Context::set('hotopay_config', Fixture::config());
            self::assertOk($controller->procHotopayPayProcess() ?? new \BaseObject(), $method);
            self::_assertSafe(self::_compile($controller), '결제 진행 화면 ' . $method);
        }
    }

    public function testIndexIsAdminOnly(): void
    {
        $html = self::_render('HotopayView', 'dispHotopayIndex', [], Fixture::adminSrl());
        self::assertContains('HotoPay 인덱스 페이지', $html, '회원 번호와 상관없이 최고관리자에게 표시한다');
        foreach ([Fixture::member(), null] as $memberSrl)
        {
            Fixture::actAs($memberSrl);
            self::assertThrows(\Rhymix\Framework\Exception::class, fn() => \HotopayView::getInstance()->dispHotopayIndex(), $memberSrl ? '일반 회원' : '비회원');
        }
    }

    // ---- 결제 결과 화면의 적립 포인트 안내 ----

    /** @param ?int $memberSrl 화면을 여는 회원. null이면 비회원 */
    private static function _renderResult(object $purchase, ?int $memberSrl): string
    {
        \Context::set('purchase', null);
        return self::_render('HotopayView', 'dispHotopayOrderResult', ['order_id' => Pg::orderId($purchase)], (int)$memberSrl);
    }

    public function testOrderResultShowsRewardPoint(): void
    {
        $member = Fixture::member();
        foreach ([
            ['card', 1500, 'DONE', '적립해드렸습니다', '적립해드리겠습니다'],
            ['v_account', 1500, 'WAITING_FOR_DEPOSIT', '적립해드리겠습니다', '적립해드렸습니다'],
            ['n_account', 1500, 'WAITING_FOR_DEPOSIT', '적립해드리겠습니다', '적립해드렸습니다'],
            ['card', 0, 'DONE', '구매가 완료되었습니다', 'Swal.fire'],
        ] as [$method, $rewardPoint, $status, $expected, $unexpected])
        {
            $purchase = Fixture::purchase($member, ['pay_method' => $method, 'reward_point' => $rewardPoint, 'pay_data' => $method === 'n_account' ? '{"depositor_name":"홍길동"}' : '']);
            $payment = ['method' => $method === 'card' ? '카드' : '가상계좌', 'status' => $status];
            if ($method === 'v_account')
            {
                $payment['virtualAccount'] = ['bank' => '테스트', 'accountNumber' => '123', 'customerName' => '홍길동', 'dueDate' => date('c', time() + 86400)];
            }
            MockPgServer::on('POST', Pg::TOSS . 'pay_' . $purchase->purchase_srl, 200, Pg::tossPayment($purchase, $payment));
            $vars = $method === 'n_account' ? Pg::vars($purchase, 'n_account') : Pg::tossVars($purchase);
            self::assertOk((new PaymentService())->processPayStatus($vars, Fixture::actAs($member), Fixture::config()), $method);
            self::assertSame($status, Fixture::status($purchase));

            $html = self::_renderResult($purchase, $member);
            self::assertContains($expected, $html, "{$method} {$rewardPoint}");
            self::assertNotContains($unexpected, $html, "{$method} {$rewardPoint}");
            self::assertSame($rewardPoint > 0, strpos($html, '"1,500"') !== false, "{$method} {$rewardPoint} 적립 포인트");
        }
        self::assertSame(1500, Fixture::point($member), '입금 대기 주문의 포인트는 아직 적립하지 않는다');
    }

    /** 라이선스가 없으면 포인트를 적립하지 않으므로, 적립했다고 안내하거나 환불할 때 회수하면 안 된다. */
    public function testRewardPointRequiresLicense(): void
    {
        $product = Fixture::product();
        $option = Fixture::option($product);
        foreach (['유효' => ['+1 year', 100, 1100], '만료' => ['-1 day', 0, 1000]] as $name => [$expiry, $rewardPoint, $paidPoint])
        {
            $member = Fixture::member(1000);
            Fixture::setConfig(['purchase_reward_point_percent' => 0.1, 'hotopay_license_key' => License::issue(null, $expiry)]);
            $vars = (object)['pay_method' => 'n_account', 'purchase_info' => [['product_srl' => (string)$product, 'option_srl' => (string)$option]]];
            self::assertOk((new OrderService())->createOrder($vars, Fixture::actAs($member), Fixture::config()), $name);
            $purchase = Fixture::purchasesOf($member)[0];
            self::assertSame($rewardPoint, (int)$purchase->reward_point, $name);

            self::assertOk((new PaymentService())->processPayStatus(Pg::vars($purchase, 'n_account'), Fixture::actAs($member), Fixture::config()), $name);
            self::assertSame($rewardPoint > 0, strpos(self::_renderResult($purchase, $member), 'Swal.fire') !== false, $name . ' 적립 안내');
            self::assertOk((new PurchaseStateService())->activatePurchase((int)$purchase->purchase_srl), $name);
            self::assertSame($paidPoint, Fixture::point($member), $name . ' 결제 후');
            self::assertOk((new PurchaseStateService())->refundPurchase((int)$purchase->purchase_srl), $name);
            self::assertSame(['REFUNDED', 1000], [Fixture::status($purchase), Fixture::point($member)], $name . ' 환불 후');
        }
    }

    /** 세션에 결제 결과가 남아 있어도 다른 회원으로 로그인했으면 주문 정보를 전달하지 않는다. */
    public function testOrderResultPurchaseOwner(): void
    {
        $owner = Fixture::member();
        $purchase = Fixture::purchase($owner, ['pay_status' => 'DONE', 'reward_point' => 1500]);
        $_SESSION['hotopay_' . Pg::orderId($purchase)] = (object)['p_status' => 'success', 'method' => 'point', 'orderId' => Pg::orderId($purchase), 'product_title' => '상품', 'amount' => 0];
        foreach ([[$owner, true], [Fixture::adminSrl(), true], [null, true], [Fixture::member(), false]] as [$viewer, $isShown])
        {
            $html = self::_renderResult($purchase, $viewer);
            self::assertSame([$isShown, $isShown], [strpos($html, '적립해드렸습니다') !== false, (\Context::get('purchase')->purchase_srl ?? null) == $purchase->purchase_srl], '화면을 연 회원: ' . json_encode($viewer));
            self::assertContains('구매가 완료되었습니다', $html);
        }
    }

    /** 이전 버전이 세션에 배열로 저장한 실패 결과. PHP 경고가 나면 러너가 실패로 센다. */
    public function testOrderResultOfArrayPayload(): void
    {
        $member = Fixture::member();
        $purchase = Fixture::purchase($member, ['pay_status' => 'FAILED', 'reward_point' => 1500]);
        $orderId = Pg::orderId($purchase);
        foreach ([
            [['code' => 'REJECT', 'message' => '한도 초과'], ['구매를 실패하였습니다', 'REJECT', '한도 초과']],
            [['status' => 'CANCELED'], ['구매를 취소하였습니다', 'FAILED_PURCHASE']],
            [[], ['구매를 실패하였습니다', '결제를 실패하였습니다.']],
        ] as [$payload, $expected])
        {
            $_SESSION['hotopay_' . $orderId] = $payload + ['p_status' => 'failed', 'orderId' => $orderId];
            $html = self::_renderResult($purchase, $member);
            self::assertSame('order_failed', preg_replace('/\.html$/', '', \HotopayView::getInstance()->getTemplateFile()));
            foreach ([$orderId, ...$expected] as $text)
            {
                self::assertContains($text, $html);
            }
            self::assertNotContains('Swal.fire', $html, '실패한 주문에는 적립 안내를 표시하지 않는다');
        }
    }

    public function testOrderResultWithoutPayment(): void
    {
        Fixture::actAs(Fixture::member());
        foreach ([[], ['order_id' => 'HT9999999'], ['order_id' => ['HT1234']]] as $vars)
        {
            Fixture::request($vars, 'GET');
            self::assertError(\HotopayView::getInstance()->dispHotopayOrderResult(), '결제 데이터가 없습니다', json_encode($vars));
        }
    }

    /** 다른 모듈이 지정한 이동 주소는 한 번만 사용한다. */
    public function testOrderResultReturnUrls(): void
    {
        $member = Fixture::member();
        $purchase = Fixture::purchase($member);
        $_SESSION['hotopay_' . Pg::orderId($purchase)] = ['p_status' => 'failed', 'orderId' => Pg::orderId($purchase)];
        $_SESSION['__hotopay_purchase_success_after_url__'] = '/hptest-success';
        $_SESSION['__hotopay_purchase_failed_after_url__'] = '/hptest-failed';
        self::_renderResult($purchase, $member);
        self::assertSame(['/hptest-success', '/hptest-failed'], [\Context::get('purchase_success_after_url'), \Context::get('purchase_failed_after_url')]);
        self::_renderResult($purchase, $member);
        foreach (['purchase_success_after_url', 'purchase_failed_after_url'] as $name)
        {
            self::assertContains('dispHotopayOrderList', \Context::get($name), $name);
        }
    }
}
