<?php
/**
 * Hoto Pay
 * Hoto Pay Controller
 *
 * Copyright (c) Waterticket
 *
 * Generated with https://www.poesis.org/tools/modulegen/
 *
 * @package HotoPay
 * @author Waterticket
 * @copyright Copyright (c) Waterticket
 */

use Rhymix\Modules\Hotopay\Notify\PurchaseStatusUpdateAfterTrigger;
use Rhymix\Modules\Hotopay\Notify\PurchaseActiveAfterTrigger;
use Rhymix\Modules\Hotopay\Notify\PurchaseRefundAfterTrigger;
use Rhymix\Modules\Hotopay\Notify\SubscriptionRenewAfterTrigger;
use Rhymix\Modules\Hotopay\Services\NotificationService;
use Rhymix\Modules\Hotopay\Services\OrderService;
use Rhymix\Modules\Hotopay\Services\PaymentService;
use Rhymix\Modules\Hotopay\Services\PurchaseStateService;

class HotopayController extends Hotopay
{
	/**
	 * PG사로 데이터를 넘기기 전에 Form에서 넘어온 데이터를 처리합니다
	 *
	 * @return void
	 */
	public function procHotopayOrderProcess()
	{
		$output = (new OrderService())->createOrder(Context::getRequestVars(), Context::get('logged_info') ?: null, $this->getConfig());
		if (!$output->toBool())
		{
			return $output;
		}

		if (Context::getRequestMethod() == 'JSON')
		{
			$this->add('order_id', PurchaseStateService::formatOrderId($output->get('order_id')));
			$this->add('order_name', $output->get('order_name'));
			$this->adds($output->get('json_response'));
		}
		else
		{
			header('HTTP/1.1 307 Temporary move');
			header('Location: ' . getNotEncodedUrl('','mid','hotopay','act','procHotopayPayProcess','order_id',$output->get('order_id')));
		}
	}

	public function procHotopayPayProcess()
	{
		$config = $this->getConfig();
		$vars = Context::getRequestVars();
		$logged_info = Context::get('logged_info');

		$output = (new OrderService())->buildPayProcessViewData((int)($vars->order_id ?? 0), $logged_info ?: new stdClass(), $config);
		if (!$output->toBool())
		{
			return $output;
		}

		Context::set('logged_info', $logged_info);
		Context::set('hotopay_config', $config);
		Context::set('vars', $vars);
		Context::set('purchase', $output->get('purchase'));

		$this->setTemplateFile('pay_process');
	}

	/**
	 * PG사에서 넘어온 결제 데이터를 처리합니다
	 * Success라면 결제 승인 명령을 PG사로 보냅니다
	 *
	 * @return void
	 */
	public function procHotopayPayStatus()
	{
		$output = (new PaymentService())->processPayStatus(Context::getRequestVars(), Context::get('logged_info') ?: null, $this->getConfig());
		if (!$output->toBool())
		{
			return $output;
		}

		$this->setRedirectUrl(getNotEncodedUrl('','mid','hotopay','act','dispHotopayOrderResult','order_id',$output->get('order_id')));
	}

	/**
	 * PG사의 웹훅을 처리하고 HTTP 상태 코드를 설정합니다
	 *
	 * @param string $event 웹훅 종류
	 * @param ?Payple $payple_client 페이플 환불을 검증할 때 사용할 클라이언트
	 * @return BaseObject
	 */
	private function _handleWebhook(string $event, ?Payple $payple_client = null): BaseObject
	{
		Context::setRequestMethod('JSON');
		Context::setResponseMethod('JSON');

		$output = (new PaymentService())->handleWebhook($event, Context::getRequestVars(), $this->getConfig(), $payple_client);
		http_response_code($output->getHttpStatusCode());
		return $output;
	}

	/**
	 * 웹훅을 처리하고 PG사가 사용하는 형식의 JSON으로 응답합니다
	 *
	 * @param string $event 웹훅 종류
	 * @return never
	 */
	private function _respondWebhook(string $event): never
	{
		$output = $this->_handleWebhook($event);
		die(json_encode(array("status" => $output->toBool() ? "success" : "fail", "message" => $output->getMessage())));
	}

	/**
	 * Toss Payments에서 넘어오는 결제 Callback을 처리합니다
	 *
	 * @return void
	 */
	public function procHotopayTossPaymentsCallback()
	{
		$this->_respondWebhook('toss_deposit');
	}

	public function procHotopayTossPaymentsCallbackStatusChanged()
	{
		$this->_respondWebhook('toss_status');
	}

	/**
	 * 아임포트에서 넘어오는 결제 Callback을 처리합니다
	 *
	 * @return void
	 */
	public function procHotopayIamportCallback()
	{
		$this->_respondWebhook('iamport');
	}

	protected function getPaypleCallbackClient(): Payple
	{
		return new Payple();
	}

	public function procHotopayPaypleCallback()
	{
		return $this->_handleWebhook('payple', $this->getPaypleCallbackClient());
	}

	/**
	 * 결제가 완료되었다면 결제 완료 알림을 보내며, 상품 구매를 최종 승인합니다
	 *
	 * @param int $purchase_srl 결제 번호를 받습니다.
	 * @param int $member_srl 하위 호환을 위해 유지하는 값입니다. 상품은 항상 주문한 회원에게 지급됩니다.
	 * @return BaseObject
	 */
	public function _ActivePurchase($purchase_srl, $member_srl = -1)
	{
		return (new PurchaseStateService())->activatePurchase((int)$purchase_srl, (int)$member_srl);
	}

	/**
	 * PG사와 통신하여 결제를 환불합니다.
	 *
	 * @param int $purchase_srl 결제 번호입니다.
	 * @param string $cancel_reason 환불 사유입니다. 클라이언트에게 보여집니다.
	 * @param int $cancel_amount 환불 금액입니다. -1이면 전체환불, 0보다 크면 입력한 금액만큼 환불합니다.
	 * @param array $bank_info 환불 은행 정보입니다. 가상 계좌 결제에서만 사용됩니다.
	 * @return object
	 */
	public function _CancelPurchase($purchase_srl, $cancel_reason = 'Hotopay Refund', $cancel_amount = -1, $bank_info = array())
	{
		$cancel_amount = filter_var($cancel_amount, FILTER_VALIDATE_INT);
		if ($cancel_amount === false)
		{
			return $this->createObject(-1, '환불 금액이 올바르지 않습니다.');
		}

		return (new PurchaseStateService())->cancelPurchase((int)$purchase_srl, $cancel_reason ?: 'Hotopay Refund', $cancel_amount, (array)$bank_info);
	}

	/**
	 * Hotopay에서 결제 취소 처리를 합니다.
	 *
	 * @param int $purchase_srl 결제 번호입니다.
	 * @param array $output_data PG사에서 받은 환불 정보입니다. pay_data에 json으로 저장됩니다.
	 * @return object
	 */
	public function _RefundProcess($purchase_srl, $output_data = [])
	{
		return (new PurchaseStateService())->refundPurchase((int)$purchase_srl, $output_data);
	}

	/**
	 * 구매시 사용한 포인트를 환불해주는 함수입니다.
	 *
	 * @param int $purchase_srl 결제 번호입니다.
	 * @return void
	 */
	public function refundUsedPoint(int $purchase_srl)
	{
		(new PurchaseStateService())->refundUsedPoint($purchase_srl);
	}

	/**
	 * 결제 상태에 따라서 알림을 보내주는 함수 입니다.
	 *
	 * @param string $status 상태코드 입니다.
	 * @param object $purchase_data 결제 데이터입니다. DB에서 나온 데이터를 그대로 넣어주시면 됩니다.
	 * @return void
	 */
	public function _MessageMailer($status, $purchase_data)
	{
		return (new NotificationService())->messageMailer($status, $purchase_data);
	}

	/**
	 * 결제 상태에 따라 관리자에게 알림을 보내주는 함수입니다.
	 *
	 * @param string $status 상태코드 입니다.
	 * @param object $purchase 결제 데이터입니다. DB에서 나온 데이터를 그대로 넣어주시면 됩니다.
	 * @return void
	 */
	public function _AdminMailer($status, $purchase)
	{
		(new NotificationService())->adminMailer($status, $purchase);
	}

	/**
	 * 멤버 정보에 있는 메일 주소로 메일을 보내는 함수입니다.
	 *
	 * @param int $member_srl 멤버 번호입니다.
	 * @param string $mail_title 메일 제목입니다.
	 * @param string $mail_content 메일 내용입니다.
	 * @return boolean
	 */
	public function _sendMail($member_srl, $mail_title, $mail_content)
	{
		return (new NotificationService())->sendMail($member_srl, $mail_title, $mail_content);
	}

	/**
	 * 멤버 정보에 있는 전화번호로 SMS를 보내는 함수입니다.
	 *
	 * @param int $member_srl 멤버 번호입니다.
	 * @param string $content SMS 내용입니다.
	 * @return void
	 */
	public function _sendSMS($member_srl, $content)
	{
		return (new NotificationService())->sendSMS($member_srl, $content);
	}

	public function clearPurchasedCartItem($purchase): object
	{
		$items = HotopayModel::getPurchaseItems($purchase->purchase_srl);
		$member_srl = $purchase->member_srl;

		$oDB = DB::getInstance();
		$oDB->begin();
		foreach ($items as $item)
		{
			$args = new stdClass();
			$args->member_srl = $member_srl;
			$args->product_srl = $item->product_srl;
			$args->option_srl = $item->option_srl;
			$args->quantity = $item->quantity;
			$output = executeQuery('hotopay.deleteCartItemWithData', $args);
			if(!$output->toBool())
			{
				$oDB->rollback();
				throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
			}
		}

		$oDB->commit();
		$this->deleteCache('cart_item_count_' . $member_srl);
		return new BaseObject();
	}

	/**
	 * 멤버 메뉴에 목록을 추가합니다
	 *
	 * @param object $obj member.getMemberMenu 트리거 데이터가 들어있습니다.
	 * @return void
	 */
	public function triggerAddMemberMenu($obj)
	{
		$logged_info = Context::get('logged_info');
		if ($logged_info->is_admin === 'Y')
		{
			$oMemberController = MemberController::getInstance();
			$url = getUrl('', 'mid', 'hotopay', 'act', 'dispHotopayOrderList', 'target_member_srl', $obj->member_srl);
			$oMemberController->addMemberPopupMenu($url, '회원 구매 기록');
		}
	}

	/**
	 * 쇼핑몰 게시판에 글을 쓸 경우 상품을 등록합니다.
	 *
	 * @param object $obj document.insertDocument 트리거 데이터가 들어있습니다.
	 * @return void
	 */
	public function triggerAfterInsertDocument($obj)
	{
		$module_info = ModuleModel::getModuleInfoByMid($obj->mid);
		if (!in_array($module_info->module_srl, $this->getConfig()->board_module_srl) || !isset($obj->sale_option))
		{
			return;
		}

		$product_vars = $this->_buildProductVars($obj, false);
		$product_vars->product_srl = null;
		$product_vars->document_srl = $obj->document_srl;
		HotopayAdminController::getInstance()->procHotopayAdminInsertProduct($product_vars, true);
	}

	/**
	 * 게시글 작성 요청에서 상품 등록에 필요한 값만 복사합니다.
	 *
	 * 요청에 포함된 상품 번호, 회원 번호, 마켓 번호, 파일 번호와 경로는 신뢰할 수 없으므로 복사하지 않습니다.
	 *
	 * @param object $obj document 트리거 데이터가 들어있습니다.
	 * @param bool $keep_option_srl 기존 옵션을 수정할 수 있도록 옵션 번호를 유지할지 여부입니다.
	 * @return stdClass
	 */
	private function _buildProductVars($obj, bool $keep_option_srl): stdClass
	{
		$sale_option = array();
		foreach ((array)$obj->sale_option as $option)
		{
			$option = (array)$option;
			$sale_option[] = array(
				'option_srl' => $keep_option_srl ? (int)($option['option_srl'] ?? 0) : 0,
				'title' => $option['title'] ?? '',
				'description' => $option['description'] ?? '',
				'price' => (int)preg_replace('/[^\d]/', '', is_scalar($option['price'] ?? null) ? (string)$option['price'] : ''),
				'stock' => $option['stock'] ?? 0,
				'infinity_stock' => $option['infinity_stock'] ?? 'N',
				'billing_period_date' => $option['billing_period_date'] ?? 0,
				'extra_vars' => $option['extra_vars'] ?? null,
			);
		}

		$product_vars = new stdClass();
		$product_vars->product_name = $obj->title;
		$product_vars->product_des = $obj->sub_title ?? '';
		$product_vars->product_sale_price = $sale_option ? min(array_column($sale_option, 'price')) : -1;
		$product_vars->product_original_price = $product_vars->product_sale_price;
		$product_vars->product_buyer_group = 0;
		$product_vars->product_pic = $obj->product_pic ?? null;
		$product_vars->extra_vars = (object)($obj->extra_vars ?? array());
		$product_vars->sale_option = $sale_option;
		foreach (array('tax_rate', 'is_adult', 'is_billing', 'allow_use_point', 'auto_calc_price', 'remove_img') as $key)
		{
			$product_vars->{$key} = $obj->{$key} ?? null;
		}
		return $product_vars;
	}

	/**
	 * 쇼핑몰 게시판에 글을 쓸 경우 상품을 등록합니다.
	 *
	 * @param object $obj document.insertDocument 트리거 데이터가 들어있습니다.
	 * @return void
	 */
	public function triggerAfterUpdateDocument($obj)
	{
		$module_info = ModuleModel::getModuleInfoByMid($obj->mid);
		if (!in_array($module_info->module_srl, $this->getConfig()->board_module_srl) || !isset($obj->sale_option))
		{
			return;
		}

		// 요청에 포함된 hotopay_product_srl 대신, 수정한 글에 실제로 연결된 상품만 수정합니다.
		$oProduct = HotopayModel::getProductByDocumentSrl((int)$obj->document_srl);
		$logged_info = Context::get('logged_info');
		if (empty($oProduct->product_srl) || empty($logged_info->member_srl)
			|| ((int)$oProduct->member_srl !== (int)$logged_info->member_srl && $logged_info->is_admin !== 'Y'))
		{
			return;
		}

		$product_vars = $this->_buildProductVars($obj, true);
		$product_vars->product_srl = $oProduct->product_srl;
		$product_vars->document_srl = $oProduct->document_srl;
		$product_vars->extra_vars->option_description = [];
		HotopayAdminController::getInstance()->procHotopayAdminModifyProduct($product_vars, true);
	}

	/**
	 * 카트에 상품을 넣습니다
	 *
	 * @return void
	 */
	public function procHotopayAddCartItem()
	{
		Context::setResponseMethod('JSON');
		$logged_info = Context::get('logged_info');
		$member_srl = $logged_info->member_srl;
		if(!$member_srl)
		{
			return new BaseObject(-1, '로그인이 필요합니다.');
		}

		$config = $this->getConfig();
		$current_cart_item_count = HotopayModel::getCartItemCount($member_srl);
		if($current_cart_item_count >= $config->cart_item_limit)
		{
			return new BaseObject(-1, '장바구니에는 최대 ' . $config->cart_item_limit . '개의 상품만 담을 수 있습니다.');
		}

		$product_srl = Context::get('product_srl');
		$option_srl = Context::get('option_srl');
		$quantity = OrderService::normalizePositiveInt(Context::get('quantity'));

		if (!$product_srl || !$option_srl)
		{
			return new BaseObject(-1, '필수 정보가 없습니다.');
		}
		if ($quantity === null)
		{
			return new BaseObject(-1, '상품 수량은 1 이상의 정수여야 합니다.');
		}

		$product_info = HotopayModel::getProduct($product_srl);
		if(!$product_info)
		{
			return new BaseObject(-1, '상품 정보가 없습니다.');
		}

		$option_info = HotopayModel::getOption($option_srl);
		if(!$option_info)
		{
			return new BaseObject(-1, '옵션 정보가 없습니다.');
		}

		if ($option_info->product_srl != $product_srl)
		{
			return new BaseObject(-1, '상품과 옵션이 일치하지 않습니다.');
		}

		$cart_items = HotopayModel::getCartItems($member_srl);
		foreach ($cart_items as $item)
		{
			if($item->product_srl == $product_srl && $item->option_srl == $option_srl)
			{
				return new BaseObject(-1, '이미 장바구니에 담겨있는 상품입니다.');
			}
		}

		$args = new stdClass();
		$args->member_srl = $member_srl;
		$args->product_srl = $product_srl;
		$args->option_srl = $option_srl;
		$args->quantity = $quantity;
		$args->regdate = date('YmdHis');

		HotopayModel::insertCartItem($args);
		$this->deleteCache('cart_item_count_' . $member_srl);

		$this->setMessage('장바구니에 추가되었습니다.');
	}

	/**
	 * 카트에서 선택한 상품을 제거합니다
	 *
	 * @return void
	 */
	public function procHotopayDeleteCartItem()
	{
		Context::setResponseMethod('JSON');
		$logged_info = Context::get('logged_info');
		$member_srl = $logged_info->member_srl;
		if(!$member_srl)
		{
			return new BaseObject(-1, '로그인이 필요합니다.');
		}

		$cart_item_srl = Context::get('cart_item_srl');

		if (!$cart_item_srl)
		{
			return new BaseObject(-1, '필수 정보가 없습니다.');
		}

		HotopayModel::deleteCartItem($cart_item_srl, $member_srl);
		$this->deleteCache('cart_item_count_' . $member_srl);

		$this->setMessage('장바구니에서 삭제되었습니다.');
	}

	/**
	 * 카트에 들어있는 상품의 세부 값을 변경합니다
	 *
	 * @return void
	 */
	public function procHotopayUpdateCartItem()
	{
		Context::setResponseMethod('JSON');
		$logged_info = Context::get('logged_info');
		$member_srl = $logged_info->member_srl;
		if(!$member_srl)
		{
			return new BaseObject(-1, '로그인이 필요합니다.');
		}

		$cart_item_srl = Context::get('cart_item_srl');
		$option_srl = Context::get('option_srl');
		$quantity = OrderService::normalizePositiveInt(Context::get('quantity'));

		if (!$cart_item_srl || !$option_srl)
		{
			return new BaseObject(-1, '필수 정보가 없습니다.');
		}
		if ($quantity === null)
		{
			return new BaseObject(-1, '상품 수량은 1 이상의 정수여야 합니다.');
		}

		$args = new stdClass();
		$args->cart_item_srl = $cart_item_srl;
		$args->member_srl = $member_srl;
		$args->option_srl = $option_srl;
		$args->quantity = $quantity;
		$args->regdate = date('YmdHis');

		HotopayModel::updateCartItem($args);

		$this->setMessage('장바구니가 수정되었습니다.');
	}

	public function afterCollectNotifyTriggerClasses($obj)
	{
		$obj->triggers['hotopay.updatePurchaseStatus'] = PurchaseStatusUpdateAfterTrigger::class;
		$obj->triggers['hotopay.activePurchase'] = PurchaseActiveAfterTrigger::class;
		$obj->triggers['hotopay.refundPurchase'] = PurchaseRefundAfterTrigger::class;
		$obj->triggers['hotopay.renewSubscription'] = SubscriptionRenewAfterTrigger::class;
	}
}
