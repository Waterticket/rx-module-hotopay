<?php

/**
 * Hoto Pay
 * 
 * Copyright (c) Waterticket
 * 
 * Generated with https://www.poesis.org/tools/modulegen/
 */
class HotopayAdminController extends Hotopay
{
	/** 상품 이미지가 없을 때 사용하는 기본 이미지 */
	private const NO_IMAGE_SRC = './modules/hotopay/skins/default/img/no_image.jpg';

	/**
	 * 관리자 설정 저장 액션 예제
	 */
	public function procHotopayAdminInsertConfig()
	{
		// 현재 설정 상태 불러오기
		$config = $this->getConfig();
		
		// 제출받은 데이터 불러오기
		$vars = Context::getRequestVars();

		$config->hotopay_purchase_enabled = empty($vars->hotopay_purchase_enabled) ? 'N' : 'Y';
		$config->shop_name = $vars->shop_name;
		$config->purchase_term_url = $vars->purchase_term_url;
		$config->board_module_srl = $vars->board_module_srl;
		$config->point_discount = empty($vars->point_discount) ? 'N' : 'Y';
		$config->cart_item_limit = $vars->cart_item_limit;
		$config->min_product_price = $vars->min_product_price;
		$config->purchase_reward_point_percent = $vars->purchase_reward_point_percent / 100;
		$config->change_group_to_regular_when_pay = empty($vars->change_group_to_regular_when_pay) ? 'N' : 'Y';
		$config->associate_group_srl = $vars->associate_group_srl;
		$config->regular_group_srl = $vars->regular_group_srl;
		$config->hide_options = empty($vars->hide_options) ? 'N' : 'Y';
		$config->hide_options_if_one = empty($vars->hide_options_if_one) ? 'N' : 'Y';
		$config->purchase_expire_seconds = $vars->purchase_expire_seconds;

		$config->hotopay_license_key = $vars->hotopay_license_key;

		$config->hotopay_currency_renew_api_type = $vars->hotopay_currency_renew_api_type;
		// 저장된 API 키는 화면에 표시하지 않으므로, 빈 값으로 제출되면 기존 값을 유지
		foreach (array('fixer_io_api_key', 'exchangeratehost_api_key') as $secret_name)
		{
			if (($vars->{$secret_name} ?? '') !== '')
			{
				$config->{$secret_name} = $vars->{$secret_name};
			}
		}

		$config->hotopay_billingkey_encryption = $vars->hotopay_billingkey_encryption;
		$config->hotopay_aws_kms_arn = $vars->hotopay_aws_kms_arn;
		
		// 변경된 설정을 저장
		$output = $this->setConfig($config);
		if (!$output->toBool())
		{
			return $output;
		}
		
		// 설정 화면으로 리다이렉트
		$this->setMessage('success_registed');
		$this->setRedirectUrl(Context::get('success_return_url'));
	}

	public function procHotopayAdminInsertPaymentGatewayConfig()
	{
		// 현재 설정 상태 불러오기
		$config = $this->getConfig();
		
		// 제출받은 데이터 불러오기
		$vars = Context::getRequestVars();

		$config->toss_enabled = empty($vars->toss_enabled) ? 'N' : 'Y';
		$config->toss_payments_list = $vars->toss_payments_list ?? array();
		$config->toss_payments_client_key = $vars->toss_payments_client_key;
		$config->toss_payments_install_month = $vars->toss_payments_install_month;
		$config->toss_payments_max_install_month = $vars->toss_payments_max_install_month;
		$config->toss_payments_widget_enabled = empty($vars->toss_payments_widget_enabled) ? 'N' : 'Y';
		$config->toss_payments_billing_enabled = empty($vars->toss_payments_billing_enabled) ? 'N' : 'Y';
		$config->toss_payments_billing_client_key = $vars->toss_payments_billing_client_key;

		$config->paypal_enabled = empty($vars->paypal_enabled) ? 'N' : 'Y';
		$config->paypal_client_key = $vars->paypal_client_key;

		$config->kakaopay_enabled = empty($vars->kakaopay_enabled) ? 'N' : 'Y';
		$config->kakaopay_cid_key = $vars->kakaopay_cid_key;
		$config->kakaopay_install_month = $vars->kakaopay_install_month;
		
		$config->iamport_enabled = empty($vars->iamport_enabled) ? 'N' : 'Y';
		$config->iamport_mid = $vars->iamport_mid;
		$config->iamport_rest_api_key = $vars->iamport_rest_api_key;

		$config->inicis_enabled = empty($vars->inicis_enabled) ? 'N' : 'Y';
		$config->inicis_mid = $vars->inicis_mid;
		$config->inicis_list = $vars->inicis_list;

		$config->payple_enabled = empty($vars->payple_enabled) ? 'N' : 'Y';
		$config->payple_server = $vars->payple_server ?? 'demo';
		$config->payple_list = $vars->payple_list;
		$config->payple_cst_id = $vars->payple_cst_id;
		$config->payple_referer_domain = preg_replace('#^[^:/.]*[:/]+#i', '', $vars->payple_referer_domain);
		$config->payple_purchase_type = $vars->payple_purchase_type;
		$config->payple_billing_enabled = empty($vars->payple_billing_enabled) ? 'N' : 'Y';
		$config->payple_billing_payments_list = $vars->payple_billing_payments_list;

		$config->n_account_enabled = empty($vars->n_account_enabled) ? 'N' : 'Y';
		$config->n_account_string = $vars->n_account_string;

		// 저장된 비밀 키는 화면에 표시하지 않으므로, 빈 값으로 제출되면 기존 값을 유지
		foreach (array(
			'toss_payments_secret_key',
			'toss_payments_billing_secret_key',
			'paypal_secret_key',
			'kakaopay_admin_key',
			'kakaopay_cid_secret_key',
			'iamport_rest_api_secret',
			'payple_cust_key',
			'payple_refund_key',
		) as $secret_name)
		{
			if (($vars->{$secret_name} ?? '') !== '')
			{
				$config->{$secret_name} = $vars->{$secret_name};
			}
		}
		
		// 변경된 설정을 저장
		$output = $this->setConfig($config);
		if (!$output->toBool())
		{
			return $output;
		}
		
		// 설정 화면으로 리다이렉트
		$this->setMessage('success_registed');
		$this->setRedirectUrl(Context::get('success_return_url'));
	}

	public function procHotopayAdminInsertProduct($vars = null, bool $manual_insert = false)
	{
		// 현재 설정 상태 불러오기
		$config = $this->getConfig();
		$logged_info = Context::get('logged_info');
		
		// 제출받은 데이터 불러오기
		if ($vars === null)
		{
			$vars = Context::getRequestVars();
		}

		$product_srl = ($vars->product_srl ?? 0) ?: getNextSequence();

		$args = new BaseObject();
		$args->member_srl = ($manual_insert && isset($vars->member_srl)) ? $vars->member_srl : $logged_info->member_srl;
		$args->product_srl = $product_srl;
		$args->product_name = $vars->product_name;
		$args->product_des = $vars->product_des;
		$args->product_sale_price = $vars->product_sale_price;
		$args->product_original_price = $vars->product_original_price;
		$args->product_pic_src = '';
		$args->product_pic_srl = 0;
		$args->document_srl = ($vars->document_srl ?? 0) ?: 0;
		$args->tax_rate = ($vars->tax_rate ?? 0) ?: 0;
		$args->is_adult = (($vars->is_adult ?? 'N') == 'Y') ? 'Y' : 'N';
		$args->is_billing = (($vars->is_billing ?? 'N') == 'Y') ? 'Y' : 'N';
		$args->allow_use_point = (($vars->allow_use_point ?? 'N') == 'Y') ? 'Y' : 'N';
		$args->market_srl = ($vars->market_srl ?? 0) ?: 0;
		$auto_calc_price = ($vars->auto_calc_price ?? 'N') ?: 'N';

		if (empty($args->product_sale_price) || empty($args->product_original_price))
		{
			if ($auto_calc_price == 'Y')
			{
				$min_price = -1;
				foreach ($vars->sale_option as $item)
				{
					if ($min_price == -1 || $min_price > $item['price'])
					{
						$min_price = $item['price'];
					}
				}

				$args->product_sale_price = $min_price;
				$args->product_original_price = $min_price;
			}
			else
			{
				return $this->createObject(-1, "필수 값이 누락되었습니다.");
			}
		}

		if (($config->min_product_price > 0) && ($args->product_sale_price < $config->min_product_price) && ($this->user->is_admin !== 'Y')) {
			return $this->createObject(-1, "최소 판매가는 {$config->min_product_price}원 입니다.");
		}

		if (!empty($vars->product_pic))
		{
			$output = $this->_insertProductImage($vars->product_pic, (int)$product_srl);
			if (!$output->toBool())
			{
				return $output;
			}
			$args->product_pic_src = $output->get('uploaded_filename');
			$args->product_pic_srl = $output->get('file_srl');
		}
		// 다른 파일을 상품 이미지로 연결할 수 없도록, 기존 이미지는 관리자만 지정할 수 있음
		else if ($this->user->is_admin === 'Y' && !empty($vars->product_pic_org_srl) && !empty($vars->product_pic_org_src))
		{
			$args->product_pic_src = $vars->product_pic_org_src;
			$args->product_pic_srl = $vars->product_pic_org_srl;
		}
		else
		{
			$args->product_pic_src = self::NO_IMAGE_SRC;
			$args->product_pic_srl = 0;
		}

		// \n을 <br>로 변환하는 함수
		// $contents = nl2br($vars->product_option);
		$args->product_option = ''; // 사용 안함
		$args->product_buyer_group = $vars->product_buyer_group;
		$args->extra_vars = serialize($vars->extra_vars ?? new stdClass());
		$args->regdate = time();

		// 이미 존재하는 상품 번호라면 다른 상품에 옵션이 추가되지 않도록 중단
		$output = executeQuery("hotopay.insertProduct", $args);
		if (!$output->toBool())
		{
			if (!empty($vars->product_pic))
			{
				FileController::getInstance()->deleteFile($args->product_pic_srl);
			}
			return $output;
		}

		foreach ($vars->sale_option as $item)
		{
			$item = (object) $item;
			$obj = new stdClass();
			$obj->option_srl = (!empty($item->option_srl)) ? $item->option_srl : getNextSequence();
			$obj->product_srl = $product_srl;
			$obj->title = $item->title;
			$obj->description = $item->description ?? "";
			$obj->price = $item->price;
			$obj->stock = $item->stock ?: 0;
			$obj->infinity_stock = $item->infinity_stock ?? "N";
			$obj->billing_infinity_stock = $item->infinity_stock ?? "N";
			$obj->billing_period_date = $item->billing_period_date ?: 30;
			$obj->status = 'visible';
			$obj->extra_vars = $item->extra_vars ? serialize((object) $item->extra_vars) : serialize(new stdClass());
			$obj->regdate = time();

			$item_output = executeQuery("hotopay.insertProductOption", $obj);
			if(!$item_output->toBool())
			{
				return $item_output;
			}
		}

		
		// 설정 화면으로 리다이렉트
		if (!$manual_insert)
		{
			$this->setMessage('success_registed');
			$this->setRedirectUrl(Context::get('success_return_url'));
		}

		return $args;
	}

	/**
	 * 업로드한 상품 이미지를 검증하고 저장합니다.
	 *
	 * @param mixed $upfile 업로드한 파일 정보입니다.
	 * @param int $product_srl 이미지를 연결할 상품 번호입니다.
	 * @return BaseObject uploaded_filename과 file_srl이 들어있습니다.
	 */
	private function _insertProductImage($upfile, int $product_srl)
	{
		// 요청 변수로 위조한 파일 정보와, 확장자나 Content-Type만 이미지인 파일을 차단
		if (!is_array($upfile) || !is_string($upfile['tmp_name'] ?? null) || !is_uploaded_file($upfile['tmp_name'])
			|| !in_array((new finfo(FILEINFO_MIME_TYPE))->file($upfile['tmp_name']), array('image/jpeg', 'image/png', 'image/gif'), true)
			|| !getimagesize($upfile['tmp_name']))
		{
			return $this->createObject(-1, "file ext error");
		}

		$manual_insert_file = ($this->user->is_admin === 'Y');
		$oFileController = FileController::getInstance();
		try
		{
			$output = $oFileController->insertFile($upfile, Context::get('module_info')->module_srl ?? 0, $product_srl, 0, $manual_insert_file);
		}
		catch (\Rhymix\Framework\Exception $e)
		{
			return $this->createObject(-1, $e->getMessage());
		}

		if ($output->toBool())
		{
			$oFileController->setFilesValid($product_srl);
		}
		return $output;
	}

	public function procHotopayAdminPurchaseStatusChange()
	{
		$vars = Context::getRequestVars();
		$oHotopayController = getController('hotopay');
		$oHotopayModel = getModel('hotopay');

		$status = $vars->status; //"DONE"
		$purchase_srl = $vars->purchase_srl;

		$purchase_id = $vars->purchase_id;
		if(isset($purchase_id) && empty($purchase_srl))
		{
			$purchase_srl = substr($purchase_id, 2); // HTxxxx 형식일경우 자르기
		}

		$purchase_data = $oHotopayModel->getPurchase($purchase_srl);
		if (empty($purchase_data->purchase_srl))
		{
			return $this->createObject(-1, 'msg_not_exist_data');
		}

		$output = $this->createObject();
		if(strcmp($status, "DONE") === 0)
		{
			$output = $oHotopayController->_ActivePurchase($purchase_srl, $purchase_data->member_srl);
		}
		else if(strcmp($status, "CANCEL_UNPAID") === 0)
		{
			// 승인 결과를 알 수 없어 자동으로 만료되지 않는 주문을, 관리자가 PG에서 미결제를 확인한 뒤 종료
			// 결제 대기와 입금 대기 주문만 취소하며, 그 사이 결제된 주문이라도 PG에 환불을 요청하지 않음
			$oStateService = new \Rhymix\Modules\Hotopay\Services\PurchaseStateService();
			$output = $oStateService->withPurchaseLock((int)$purchase_data->purchase_srl, fn() => $oStateService->failOrCancelPurchase((int)$purchase_data->purchase_srl, 'CANCELED'));
			if ($output->toBool() && !$output->get('changed'))
			{
				return $this->createObject(-1, '이미 처리된 주문이라 취소하지 않았습니다. 주문 상태를 다시 확인해주세요.');
			}
		}
		else if(strcmp($status, "CANCEL") === 0)
		{
			$cancel_reason = $vars->cancel_reason ?? '';
			$cancel_amount = $vars->cancel_amount ?? -1;
			$bank_info = array(
                "bank" => $vars->bank ?? '',
                "accountNumber" => $vars->accountNumber ?? '',
                "holderName" => $vars->holderName ?? '',
            );

			$output = $oHotopayController->_CancelPurchase($purchase_srl, $cancel_reason, $cancel_amount, $bank_info);
		}

		if (!$output->toBool())
		{
			return $this->createObject(-1, $output->getMessage());
		}

		$this->setMessage('success_registed');
		$this->setRedirectUrl(Context::get('success_return_url') ?? getNotEncodedUrl("","module","admin","act","dispHotopayAdminPurchaseList"));
	}

	public function procHotopayAdminInsertPurchase()
	{
		$vars = Context::getRequestVars();
		$oHotopayController = getController('hotopay');
		$oHotopayModel = getModel('hotopay');

		return new BaseObject(-1, '준비중입니다.');

		$product = $oHotopayModel->getProduct($vars->product_srl);
		$order_id = getNextSequence();
		$title = $product->product_name;
		$target_member_srl = $vars->target_member_srl;
		$purchase_price = $vars->purchase_price;
		$product_srl = $vars->product_srl;
		$option = $vars->option_srl;
		$date = strtotime($vars->purchase_date);
		$extra_vars = $vars->extra_vars;

		$args = new stdClass();
		$args->purchase_srl = $order_id;
		$args->member_srl = $target_member_srl;
		$args->title = $title;
		$args->products = json_encode(array(
			"t" => $title,
			"bp" => array($product_srl),
			"opt" => array($product_srl => $option)
		));
		$args->pay_method = 'n_account';
		$args->product_purchase_price = $purchase_price;
		$args->product_original_price = $product->product_sale_price;
		$args->pay_status = 'DONE';
		$args->pay_data = '';
		$args->extra_vars = serialize($extra_vars ?? new stdClass());
		$args->regdate = $date;

		executeQuery('hotopay.insertPurchase', $args);

		$oHotopayController->_ActivePurchase($order_id, $target_member_srl); // 결제 물품 활성화

		$this->setMessage('success_registed');
		$this->setRedirectUrl(getNotEncodedUrl("","module","admin","act","dispHotopayAdminInsertPurchase"));
	}

	public function procHotopayAdminModifyProduct($vars = null, bool $manual_insert = false)
	{
		// 현재 설정 상태 불러오기
		$config = $this->getConfig();
		
		// 제출받은 데이터 불러오기
		if ($vars === null)
		{
			$vars = Context::getRequestVars();
		}

		if (empty($vars->product_srl))
		{
			return $this->createObject(-1, "msg_invalid_request");
		}

		$oProduct = HotopayModel::getProduct(intval($vars->product_srl));
		if (empty($oProduct->product_srl))
		{
			return $this->createObject(-1, "msg_not_exist_data");
		}
		if ($this->user->is_admin !== 'Y' && (!$this->user->member_srl || $oProduct->member_srl != $this->user->member_srl))
		{
			return $this->createObject(-1, "msg_not_permitted");
		}

		$product_srl = $oProduct->product_srl;
		$options = HotopayModel::getProductOptions($product_srl);
		foreach ($vars->sale_option as $item)
		{
			// 다른 상품의 옵션을 수정할 수 없도록 차단
			$item = (object) $item;
			if (!empty($item->option_srl) && !isset($options[$item->option_srl]))
			{
				return $this->createObject(-1, "msg_invalid_request");
			}
		}

		$args = new stdClass();
		$args->product_srl = $product_srl;
		$args->product_name = $vars->product_name;
		$args->product_des = $vars->product_des;
		$args->product_sale_price = $vars->product_sale_price;
		$args->product_original_price = $vars->product_original_price;
		$args->product_pic_src = $oProduct->product_pic_src;
		$args->product_pic_srl = $oProduct->product_pic_srl;
		$args->document_srl = ($vars->document_srl ?? 0) ?: 0;
		$args->tax_rate = ($vars->tax_rate ?? 0) ?: 0;
		$args->is_adult = (($vars->is_adult ?? 'N') == 'Y') ? 'Y' : 'N';
		$args->is_billing = (($vars->is_billing ?? 'N') == 'Y') ? 'Y' : 'N';
		$args->allow_use_point = (($vars->allow_use_point ?? 'N') == 'Y') ? 'Y' : 'N';
		$args->extra_vars = serialize($vars->extra_vars ?? new stdClass());
		$auto_calc_price = ($vars->auto_calc_price ?? 'N') ?: 'N';

		if ($auto_calc_price == 'Y')
		{
			$min_price = -1;
			foreach ($vars->sale_option as $item)
			{
				if ($min_price == -1 || $min_price > $item['price'])
				{
					$min_price = $item['price'];
				}
			}

			$args->product_sale_price = $min_price;
			$args->product_original_price = $min_price;
		}

		if (($config->min_product_price > 0) && ($args->product_sale_price < $config->min_product_price) && ($this->user->is_admin !== 'Y')) {
			return $this->createObject(-1, "최소 판매가는 {$config->min_product_price}원 입니다.");
		}

		if (!empty($vars->product_pic))
		{
			$output = $this->_insertProductImage($vars->product_pic, (int)$product_srl);
			if (!$output->toBool())
			{
				return $output;
			}
			$args->product_pic_src = $output->get('uploaded_filename');
			$args->product_pic_srl = $output->get('file_srl');
		}
		else if (!empty($vars->remove_img) || empty($oProduct->product_pic_src))
		{
			$args->product_pic_src = self::NO_IMAGE_SRC;
			$args->product_pic_srl = 0;
		}

		// \n을 <br>로 변환하는 함수
		// $contents = nl2br($vars->product_option);
		$args->product_option = ''; // 사용 안함
		$args->product_buyer_group = ($vars->product_buyer_group ?? 0) ?: 0;
		$args->regdate = time();

		$output = executeQuery("hotopay.updateProduct", $args);
		if(!$output->toBool()) return $output;

		$cache_key = 'hotopay:product:' . $product_srl;
        Rhymix\Framework\Cache::delete($cache_key);

		// 이미지가 바뀌었다면 이 상품에 첨부된 기존 이미지만 삭제
		if ($oProduct->product_pic_srl > 0 && $args->product_pic_srl != $oProduct->product_pic_srl)
		{
			$old_file = FileModel::getFile($oProduct->product_pic_srl);
			if ($old_file && $old_file->upload_target_srl == $product_srl)
			{
				FileController::getInstance()->deleteFile($old_file->file_srl);
			}
		}

		foreach ($vars->sale_option as $item)
		{
			$item = (object) $item;
			$obj = new stdClass();
			$obj->option_srl = !empty($item->option_srl) ? $item->option_srl : getNextSequence();
			$obj->product_srl = $product_srl;
			$obj->title = $item->title;
			$obj->description = $item->description ?? "";
			$obj->price = $item->price;
			$obj->stock = $item->stock ?: 0;
			$obj->infinity_stock = $item->infinity_stock ?? "N";
			$obj->billing_infinity_stock = $item->infinity_stock ?? "N";
			$obj->billing_period_date = $item->billing_period_date ?: 30;
			$obj->status = 'visible';
			$obj->extra_vars = $item->extra_vars ? serialize((object) $item->extra_vars) : serialize(new stdClass());
			$obj->regdate = time();

			if(empty($item->option_srl))
			{
				$item_output = executeQuery("hotopay.insertProductOption", $obj);
			}
			else
			{
				$item_output = executeQuery("hotopay.updateProductOption", $obj);
			}
			
			if(!$item_output->toBool())
			{
				return $item_output;
			}

			unset($options[$obj->option_srl]);
		}

		// 삭제된 옵션들
		$delete_options = [];
		foreach ($options as $option)
		{
			$delete_options[] = $option->option_srl;
		}

		if(!empty($delete_options))
		{
			$obj = new stdClass();
			$obj->option_srl = $delete_options;
			$obj->status = 'deleted';
			$output = executeQuery("hotopay.updateProductOptionStatus", $obj);
			if(!$output->toBool())
			{
				return $output;
			}
		}

		$cache_key = 'hotopay:product:' . $product_srl;
        Rhymix\Framework\Cache::delete($cache_key);
		
		// 설정 화면으로 리다이렉트
		if (!$manual_insert)
		{
			$this->setMessage('success_registed');
			$this->setRedirectUrl(Context::get('success_return_url'));
		}

		return new BaseObject();
	}

	public function procHotopayAdminDeleteProduct()
	{
		// 현재 설정 상태 불러오기
		$config = $this->getConfig();
		
		// 제출받은 데이터 불러오기
		$vars = Context::getRequestVars();

		$args = new stdClass();
		$args->product_srl = $vars->product_srl;
		$output = executeQuery('hotopay.deleteProduct', $args);
		if (!$output->toBool())
		{
			return $output;
		}

		$cache_key = 'hotopay:product:' . $vars->product_srl;
        Rhymix\Framework\Cache::delete($cache_key);

		// 설정 화면으로 리다이렉트
		$this->setMessage('success_registed');
		$this->setRedirectUrl(getNotEncodedUrl('','module','admin','act','dispHotopayAdminProductList'));
	}

	public function procHotopayAdminInsertNotification()
	{
		// 현재 설정 상태 불러오기
		$config = $this->getConfig();

		// 제출받은 데이터 불러오기
		$vars = Context::getRequestVars();

		$config->purchase_success_notification_method = $vars->purchase_success_notification_method ?? array();
		$config->purchase_success_notification_message_note_title = $vars->purchase_success_notification_message_note_title;
		$config->purchase_success_notification_message_note = $vars->purchase_success_notification_message_note;
		$config->purchase_success_notification_message_mail_title = $vars->purchase_success_notification_message_mail_title;
		$config->purchase_success_notification_message_mail = $vars->purchase_success_notification_message_mail;
		$config->purchase_success_notification_message_sms = $vars->purchase_success_notification_message_sms;

		$config->purchase_account_notification_method = $vars->purchase_account_notification_method ?? array();
		$config->purchase_account_notification_message_note_title = $vars->purchase_account_notification_message_note_title;
		$config->purchase_account_notification_message_note = $vars->purchase_account_notification_message_note;
		$config->purchase_account_notification_message_mail_title = $vars->purchase_account_notification_message_mail_title;
		$config->purchase_account_notification_message_mail = $vars->purchase_account_notification_message_mail;
		$config->purchase_account_notification_message_sms = $vars->purchase_account_notification_message_sms;

		$config->purchase_refund_notification_method = $vars->purchase_refund_notification_method ?? array();
		$config->purchase_refund_notification_message_note_title = $vars->purchase_refund_notification_message_note_title;
		$config->purchase_refund_notification_message_note = $vars->purchase_refund_notification_message_note;
		$config->purchase_refund_notification_message_mail_title = $vars->purchase_refund_notification_message_mail_title;
		$config->purchase_refund_notification_message_mail = $vars->purchase_refund_notification_message_mail;
		$config->purchase_refund_notification_message_sms = $vars->purchase_refund_notification_message_sms;

		$config->admin_mailing = empty($vars->admin_mailing) ? 'N' : 'Y';
		$config->admin_mailing_status = $vars->admin_mailing_status ?? array();

		// 변경된 설정을 저장
		$output = $this->setConfig($config);
		if (!$output->toBool())
		{
			return $output;
		}
		
		// 설정 화면으로 리다이렉트
		$this->setMessage('success_registed');
		$this->setRedirectUrl(Context::get('success_return_url'));
	}

    public function dispHotopayAdminSubscriptionIndex() 
    {
        // 현재 설정 상태 불러오기
        $config = $this->getConfig();
        
        // Context에 세팅
        Context::set('config', $config);

        $vars = Context::getRequestVars();
        $args = new \stdClass();
        $args->page = $vars->page ? $vars->page : 1;
        $args->search_target = $vars->search_target ? $vars->search_target : '';
        $args->search_keyword = $vars->search_keyword ? $vars->search_keyword : '';

        $output = HotopayModel::getSubscriptionList($args);
        Context::set('subscription_list', $output->data);
        Context::set('total_count', $output->total_count);
        Context::set('total_page', $output->total_page);
        Context::set('page', $output->page);
        Context::set('page_navigation', $output->page_navigation);
        
        // 스킨 파일 지정
        $this->setTemplateFile('index_subscription');
    }

    public function procHotopayAdminInsertSubscription() 
    {
        // 현재 설정 상태 불러오기
        $config = $this->getConfig();
        $vars = Context::getRequestVars();
        
        $args = new stdClass();
        if(!empty($vars->subscription_srl) || ($vars->subscription_srl === 0)) $args->subscription_srl = $vars->subscription_srl;
        if(!empty($vars->member_srl) || ($vars->member_srl === 0)) $args->member_srl = $vars->member_srl;
        if(!empty($vars->product_srl) || ($vars->product_srl === 0)) $args->product_srl = $vars->product_srl;
        if(!empty($vars->option_srl) || ($vars->option_srl === 0)) $args->option_srl = $vars->option_srl;
        if(!empty($vars->quantity) || ($vars->quantity === 0)) $args->quantity = $vars->quantity;
        if(!empty($vars->price) || ($vars->price === 0)) $args->price = $vars->price;
        if(!empty($vars->billing_key_idx) || ($vars->billing_key_idx === 0)) $args->billing_key_idx = $vars->billing_key_idx;
        if(!empty($vars->period) || ($vars->period === 0)) $args->period = $vars->period;
        if(!empty($vars->register_date) || ($vars->register_date === 0)) $args->register_date = $vars->register_date;
        if(!empty($vars->last_billing_date) || ($vars->last_billing_date === 0)) $args->last_billing_date = $vars->last_billing_date;
        if(!empty($vars->esti_billing_date) || ($vars->esti_billing_date === 0)) $args->esti_billing_date = $vars->esti_billing_date;
        if(!empty($vars->status) || ($vars->status === 0)) $args->status = $vars->status;
        HotopayModel::insertSubscription($args);

        $this->setMessage('success_registed');
        $this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispHotopayAdminSubscriptionIndex'));
    }

    public function procHotopayAdminUpdateSubscription() 
    {
        // 현재 설정 상태 불러오기
        $config = $this->getConfig();
        $vars = Context::getRequestVars();
        
        $args = new stdClass();
        $args->subscription_srl = $vars->subscription_srl;
        $args->member_srl = $vars->member_srl;
        $args->product_srl = $vars->product_srl;
        $args->option_srl = $vars->option_srl;
        $args->quantity = $vars->quantity;
        $args->price = $vars->price;
        $args->billing_key_idx = $vars->billing_key_idx;
        $args->period = $vars->period;
        $args->register_date = $vars->register_date;
        $args->last_billing_date = $vars->last_billing_date;
        $args->esti_billing_date = $vars->esti_billing_date;
        $args->status = $vars->status;
        HotopayModel::updateSubscription($args);

        $this->setMessage('success_updated');
        $this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispHotopayAdminSubscriptionIndex'));
    }

    public function procHotopayAdminDeleteSubscription() 
    {
        // 현재 설정 상태 불러오기
        $config = $this->getConfig();
        $vars = Context::getRequestVars();
        
        HotopayModel::deleteSubscription($vars->subscription_srl);

        $this->setMessage('success_deleted');
        $this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispHotopayAdminSubscriptionIndex'));
    }

    /**
     * 관리자가 입력한 빌링키를 모듈 설정에 따라 암호화하고, 필요하면 key_hash를 계산합니다.
     *
     * 이미 암호화된 값(none:, sodium:, awskms:)을 입력하면 복호화한 뒤 다시 암호화하며, 복호화할 수 없는 값이면 예외가 발생합니다.
     */
    private function _encryptBillingKey(object $args, bool $is_hash_needed): void
    {
        $oHotopayModel = HotopayModel::getInstance();
        $raw_key = preg_match('/^(none|sodium|awskms):/', $args->key) ? $oHotopayModel->decryptKey($args->key) : (string)$args->key;
        $args->key = $oHotopayModel->encryptKey($raw_key);
        if ($is_hash_needed)
        {
            $args->key_hash = strtoupper(hash('sha256', ($args->member_srl ?? '') . $raw_key));
        }
    }

    public function procHotopayAdminInsertBillingKey() 
    {
        // 현재 설정 상태 불러오기
        $config = $this->getConfig();
        $vars = Context::getRequestVars();
        
        $args = new stdClass();
        if(!empty($vars->key_idx) || ($vars->key_idx === 0)) $args->key_idx = $vars->key_idx;
        if(!empty($vars->member_srl) || ($vars->member_srl === 0)) $args->member_srl = $vars->member_srl;
        if(!empty($vars->pg) || ($vars->pg === 0)) $args->pg = $vars->pg;
        if(!empty($vars->type) || ($vars->type === 0)) $args->type = $vars->type;
        if(!empty($vars->key) || ($vars->key === 0)) $args->key = $vars->key;
        if(!empty($vars->key_hash) || ($vars->key_hash === 0)) $args->key_hash = $vars->key_hash;
        if(!empty($vars->payment_type) || ($vars->payment_type === 0)) $args->payment_type = $vars->payment_type;
        if(!empty($vars->alias) || ($vars->alias === 0)) $args->alias = $vars->alias;
        if(!empty($vars->number) || ($vars->number === 0)) $args->number = $vars->number;
        if(!empty($vars->regdate) || ($vars->regdate === 0)) $args->regdate = $vars->regdate;
        if (isset($args->key))
        {
            $this->_encryptBillingKey($args, empty($args->key_hash));
        }
        HotopayModel::insertBillingKey($args);

        $this->setMessage('success_registed');
        $this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispHotopayAdminBillingKeyIndex'));
    }

    public function procHotopayAdminUpdateBillingKey() 
    {
        // 현재 설정 상태 불러오기
        $config = $this->getConfig();
        $vars = Context::getRequestVars();
        
        $args = new stdClass();
        if(!empty($vars->key_idx) || ($vars->key_idx === 0)) $args->key_idx = $vars->key_idx;
        if(!empty($vars->member_srl) || ($vars->member_srl === 0)) $args->member_srl = $vars->member_srl;
        if(!empty($vars->pg) || ($vars->pg === 0)) $args->pg = $vars->pg;
        if(!empty($vars->type) || ($vars->type === 0)) $args->type = $vars->type;
        // 빈 값이면 key를 전달하지 않아 저장된 키를 유지 (updateBillingKey 쿼리는 전달되지 않은 컬럼을 변경하지 않음)
        if(!empty($vars->key) || ($vars->key === 0)) $args->key = $vars->key;
        if(!empty($vars->key_hash) || ($vars->key_hash === 0)) $args->key_hash = $vars->key_hash;
        if(!empty($vars->payment_type) || ($vars->payment_type === 0)) $args->payment_type = $vars->payment_type;
        if(!empty($vars->alias) || ($vars->alias === 0)) $args->alias = $vars->alias;
        if(!empty($vars->number) || ($vars->number === 0)) $args->number = $vars->number;
        if(!empty($vars->regdate) || ($vars->regdate === 0)) $args->regdate = $vars->regdate;
        if (isset($args->key))
        {
            // 페이플의 key_hash는 빌링키로 만들므로 다시 계산하고, 카드번호로 만드는 토스의 key_hash는 유지
            $billing_key = HotopayModel::getBillingKey((int)$vars->key_idx);
            $args->member_srl ??= $billing_key->member_srl ?? 0;
            $this->_encryptBillingKey($args, ($args->pg ?? $billing_key->pg ?? '') === 'payple');
        }
        HotopayModel::updateBillingKey($args);

        $this->setMessage('success_updated');
        $this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispHotopayAdminBillingKeyIndex'));
    }

    public function procHotopayAdminDeleteBillingKey() 
    {
        // 현재 설정 상태 불러오기
        $config = $this->getConfig();
        $vars = Context::getRequestVars();
        
        HotopayModel::deleteBillingKey($vars->key_idx);

        $this->setMessage('success_deleted');
        $this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispHotopayAdminBillingKeyIndex'));
    }

    public function procHotopayAdminInsertProductExtraInfo() 
    {
        // 현재 설정 상태 불러오기
        $config = $this->getConfig();
        $vars = Context::getRequestVars();

		$key_name = $vars->key_name;
		$data = HotopayModel::getProductExtraInfoByKeyName($key_name);
		if(!empty($data->info_srl)) {
			return new BaseObject(-1, 'msg_already_exists_key');
		}
        
        $args = new stdClass();
        $args->info_srl = getNextSequence();
        $args->product_srl = $vars->product_srl;
        $args->key_name = $vars->key_name;
        $args->type = $vars->type;
        $args->title = $vars->title;
        $args->description = $vars->description ?? '';
        $args->value = $vars->value ?? '';
        $args->placeholder = $vars->placeholder ?? '';
        $args->required = empty($vars->required) ? 'N' : 'Y';
        $args->regdate = date('Y-m-d H:i:s');
        HotopayModel::insertProductExtraInfo($args);

        $this->setMessage('success_registed');
        $this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispHotopayAdminProductExtraInfoIndex'));
    }

    public function procHotopayAdminUpdateProductExtraInfo() 
    {
        // 현재 설정 상태 불러오기
        $config = $this->getConfig();
        $vars = Context::getRequestVars();
        
        $args = new stdClass();
        $args->info_srl = $vars->info_srl;
        if(!empty($vars->product_srl) || ($vars->product_srl === 0)) $args->product_srl = $vars->product_srl;
        if(!empty($vars->key_name) || ($vars->key_name === 0)) $args->key_name = $vars->key_name;
        if(!empty($vars->type) || ($vars->type === 0)) $args->type = $vars->type;
        if(!empty($vars->title) || ($vars->title === 0)) $args->title = $vars->title;
        if(!empty($vars->description) || ($vars->description === 0)) $args->description = $vars->description;
        if(!empty($vars->value) || ($vars->value === 0)) $args->value = $vars->value;
        if(!empty($vars->placeholder) || ($vars->placeholder === 0)) $args->placeholder = $vars->placeholder;
        $args->required = empty($vars->required) ? 'N' : 'Y';
        HotopayModel::updateProductExtraInfo($args);

        $this->setMessage('success_updated');
        $this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispHotopayAdminProductExtraInfoIndex'));
    }

    public function procHotopayAdminDeleteProductExtraInfo() 
    {
        // 현재 설정 상태 불러오기
        $config = $this->getConfig();
        $vars = Context::getRequestVars();
        
        HotopayModel::deleteProductExtraInfo($vars->info_srl);

        $this->setMessage('success_deleted');
        $this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispHotopayAdminProductExtraInfoIndex'));
    }
}
