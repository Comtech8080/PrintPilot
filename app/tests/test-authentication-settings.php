<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/settings.php';
require_once __DIR__ . '/../src/security.php';
$stored = [];
function db_execute(string $sql, array $values): void { global $stored; $stored[$values['key']] = $values['value']; }
function db_one(string $sql, array $values = []): ?array {
    global $stored;
    if (str_contains($sql, 'is_open_access = TRUE')) return ['id'=>99,'role'=>'admin','permissions'=>'{}','active'=>false,'mfa_enabled'=>false];
    if (str_contains($sql, 'FROM users')) return null;
    return isset($stored[$values['key']]) ? ['value'=>$stored[$values['key']]] : null;
}
function check(bool $value, string $message): void { if (!$value) throw new RuntimeException($message); }
$allowed = ['authentication.login_required'=>['bool'], 'authentication.anonymous_role'=>['enum',['viewer','member']], 'authentication.mfa_policy'=>['enum',['optional','administrators','all']]];
// Exercise PHP's real form decoding, including the hidden checkbox default.
parse_str('authentication.login_required=0&authentication.anonymous_role=viewer&authentication.mfa_policy=optional', $post);
save_submitted_settings($allowed, $post);
check(!login_required(), 'Unchecked login requirement was not saved');
$openUser = current_user();
foreach (array_keys(available_permission_labels()) as $permission) check(user_has_permission($openUser, $permission), 'Missing open-access permission: ' . $permission);
check(require_real_user($openUser)['id']===99, 'Administration still requires login');
save_setting('authentication.mfa_policy','all');
check(!mfa_policy_requires_enrollment($openUser), 'MFA blocked open administration');
check(empty($_SESSION['user_id']), 'Open access created a persistent login');
parse_str('authentication.login_required=0&authentication.login_required=1&authentication.anonymous_role=member&authentication.mfa_policy=administrators', $post);
save_submitted_settings($allowed, $post);
check(login_required(), 'Re-enabling login failed');
check(current_user()===null, 'Open admin persisted after requiring login');
check(setting_value('authentication.anonymous_role')==='member', 'Anonymous role did not save');
check(setting_value('authentication.mfa_policy')==='administrators', 'MFA policy did not save');
save_submitted_settings($allowed, ['unlisted_setting'=>'1']);
check(count($stored)===3 && login_required(), 'Unsubmitted settings were changed');
save_submitted_settings($allowed, ['authentication.login_required'=>'0']);
check(!login_required(), 'Literal dotted key compatibility failed');
echo "Authentication form tests passed: login off/on, full admin access, MFA bypass while disabled, no persistent admin session, and omitted settings.\n";
