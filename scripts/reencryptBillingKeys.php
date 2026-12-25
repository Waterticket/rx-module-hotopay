<?php

/**
 * 평문(none:)으로 저장된 빌링키를 libsodium으로 다시 암호화하는 스크립트
 *
 * 다시 실행해도 안전하다. 실행하기 전에 hotopay_billing_key 테이블을 백업해야 한다.
 * 암호화한 뒤 files/config/config.php의 crypto.encryption_key를 잃어버리면 빌링키를 복구할 수 없다.
 *
 * 실행: php index.php hotopay.reencryptBillingKeys [--dry-run]
 * 또는: php modules/hotopay/scripts/reencryptBillingKeys.php [--dry-run]
 */

if (PHP_SAPI !== 'cli')
{
	exit;
}

require_once dirname(__DIR__, 3) . '/common/scripts/common.php';

// 옵션을 잘못 입력했을 때 실제로 변경되지 않도록, 알 수 없는 옵션이 있으면 중단한다.
$options = array_values(array_diff(array_slice($_SERVER['argv'], 1), ['hotopay.reencryptBillingKeys']));
if (array_diff($options, ['--dry-run']))
{
	echo "사용법: php index.php hotopay.reencryptBillingKeys [--dry-run]\n";
	exit(1);
}
$is_dry_run = in_array('--dry-run', $options, true);

$oDB = DB::getInstance();
$oHotopayModel = HotopayModel::getInstance();
$counts = ['target' => 0, 'success' => 0, 'changed' => 0, 'failed' => 0, 'unknown' => 0];

$rows = $oDB->query('SELECT key_idx, `key` FROM hotopay_billing_key ORDER BY key_idx')->fetchAll(PDO::FETCH_OBJ);
foreach ($rows as $row)
{
	if (!str_starts_with($row->key, 'none:'))
	{
		if (!preg_match('/^(sodium|awskms):/', $row->key))
		{
			$counts['unknown']++;
			echo sprintf("  - #%d: 암호화 방식을 알 수 없어 건너뜀\n", $row->key_idx);
		}
		continue;
	}

	$counts['target']++;
	try
	{
		$raw_key = $oHotopayModel->decryptKey($row->key);
		$encrypted_key = $oHotopayModel->encryptKey($raw_key, 'sodium');
		if ($oHotopayModel->decryptKey($encrypted_key) !== $raw_key)
		{
			throw new RuntimeException('암호화한 값을 다시 복호화할 수 없음');
		}
		if (strlen($encrypted_key) > 500)
		{
			throw new RuntimeException('암호화한 값이 key 컬럼의 길이(500)를 초과함');
		}

		// 처리하는 동안 바뀐 키를 덮어쓰지 않도록 기존 값이 그대로일 때만 변경한다.
		if (!$is_dry_run && $oDB->query('UPDATE hotopay_billing_key SET `key` = ? WHERE key_idx = ? AND BINARY `key` = ?', [$encrypted_key, $row->key_idx, $row->key])->rowCount() !== 1)
		{
			$counts['changed']++;
			echo sprintf("  - #%d: 처리하는 동안 값이 변경되어 건너뜀\n", $row->key_idx);
			continue;
		}
		$counts['success']++;
	}
	catch (Throwable $e)
	{
		$counts['failed']++;
		echo sprintf("  - #%d: 실패 (%s)\n", $row->key_idx, $e->getMessage());
	}
}

echo sprintf(
	"%s전체 %d건, 대상 %d건, %s %d건, 변경되어 건너뜀 %d건, 실패 %d건, 알 수 없는 형식 %d건\n",
	$is_dry_run ? '[dry-run] ' : '',
	count($rows),
	$counts['target'],
	$is_dry_run ? '암호화 가능' : '암호화 완료',
	$counts['success'],
	$counts['changed'],
	$counts['failed'],
	$counts['unknown']
);
if ($oHotopayModel->getConfig()->hotopay_billingkey_encryption === 'none')
{
	echo "주의: 모듈 설정의 빌링키 암호화 방식이 '사용 안함'이므로 새로 저장되는 키는 계속 평문으로 저장됩니다. 설정에서 libsodium을 선택해주세요.\n";
}

exit($counts['failed'] > 0 ? 1 : 0);
