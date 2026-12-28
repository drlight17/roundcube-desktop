<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AccountLogoController;
use App\Http\Controllers\DesktopController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\ShellController;
use Illuminate\Support\Facades\Route;

Route::get('/', [ShellController::class, 'index'])->name('desktop.home');
Route::get('/status', [ShellController::class, 'status'])->name('desktop.status');
Route::post('/desktop/test-notification', [ShellController::class, 'testNotification'])->name('desktop.test_notification');

Route::get('/setup', [AccountController::class, 'create'])->name('desktop.setup');
Route::post('/setup', [AccountController::class, 'store'])->name('desktop.setup.store');
Route::post('/accounts/autoconfig', [AccountController::class, 'autoconfig'])->name('desktop.accounts.autoconfig');
Route::post('/accounts/test-imap', [AccountController::class, 'testImap'])->name('desktop.accounts.test-imap');
Route::post('/accounts/test-smtp', [AccountController::class, 'testSmtp'])->name('desktop.accounts.test-smtp');

Route::get('/accounts/{account}/logo', [AccountLogoController::class, 'edit'])->name('desktop.accounts.logo');
Route::post('/accounts/{account}/logo', [AccountLogoController::class, 'update'])->name('desktop.accounts.logo.update');
Route::post('/accounts/{account}/logo/upload', [AccountLogoController::class, 'upload'])->name('desktop.accounts.logo.upload');
Route::post('/accounts/{account}/logo/refresh', [AccountLogoController::class, 'refreshIcons'])->name('desktop.accounts.logo.refresh');
Route::post('/accounts/{account}/logo/upload/remove', [AccountLogoController::class, 'removeUploaded'])->name('desktop.accounts.logo.upload.remove');
Route::post('/accounts/{account}/color/reset', [AccountLogoController::class, 'resetColor'])->name('desktop.accounts.color.reset');
Route::get('/accounts/{account}/edit', [AccountController::class, 'edit'])->name('desktop.accounts.edit');
Route::put('/accounts/{account}', [AccountController::class, 'update'])->name('desktop.accounts.update');
Route::post('/accounts/{account}/exclude-unread', [AccountController::class, 'excludeUnread'])->name('desktop.accounts.exclude_unread');
Route::post('/accounts/{account}/cache', [AccountController::class, 'updateCache'])->name('desktop.accounts.cache');
Route::post('/accounts/{account}/cache/clear', [AccountController::class, 'clearCache'])->name('desktop.accounts.cache.clear');
Route::post('/accounts/{account}/active', [AccountController::class, 'toggleActive'])->name('desktop.accounts.toggle_active');
Route::delete('/accounts/{account}', [AccountController::class, 'destroy'])->name('desktop.accounts.destroy');

Route::post('/accounts/{account}/tabs', [ShellController::class, 'storeTab'])->name('desktop.tabs.store');
Route::post('/accounts/{account}/tabs/batch', [ShellController::class, 'storeTabs'])->name('desktop.tabs.store-batch');
Route::post('/tabs/reorder', [ShellController::class, 'reorderTabs'])->name('desktop.tabs.reorder');
Route::post('/tabs/{key}/update', [ShellController::class, 'updateTab'])->where('key', '.+')->name('desktop.tabs.update');
Route::post('/tabs/{key}/delete', [ShellController::class, 'deleteTabMessage'])->where('key', '.+')->name('desktop.tabs.delete');
Route::post('/tabs/restore/{key}', [ShellController::class, 'restoreTab'])->where('key', '.+')->name('desktop.tabs.restore');
Route::post('/tabs/forget-closed', [ShellController::class, 'forgetClosedMessages'])->name('desktop.tabs.forget_closed');
Route::get('/desktop/clipboard', [ShellController::class, 'clipboardRead'])->name('desktop.clipboard.read');
Route::post('/desktop/clipboard', [ShellController::class, 'clipboardWrite'])->name('desktop.clipboard.write');
Route::post('/desktop/clipboard/image', [ShellController::class, 'clipboardImage'])->name('desktop.clipboard.image');
Route::get('/tabs/{key}/sender-icon', [ShellController::class, 'senderIcon'])->where('key', '.+')->name('desktop.tab.sender_icon');
Route::get('/tabs/{key}/preview', [ShellController::class, 'previewTab'])->where('key', '.+')->name('desktop.tab.preview');
Route::get('/tabs/{key}', [ShellController::class, 'tab'])->where('key', '.+')->name('desktop.tab');
Route::delete('/tabs/{key}', [ShellController::class, 'closeTab'])->where('key', '.+')->name('desktop.tabs.close');
Route::post('/tabs/{key}/close-others', [ShellController::class, 'closeOtherTabs'])->where('key', '.+')->name('desktop.tabs.close-others');
Route::post('/tabs/{key}/window', [ShellController::class, 'openTabWindow'])->where('key', '.+')->name('desktop.tabs.window');
Route::post('/tabs/{key}/pin', [ShellController::class, 'togglePin'])->where('key', '.+')->name('desktop.tabs.pin');
Route::post('/tabs/pin', [ShellController::class, 'pinTabs'])->name('desktop.tabs.pin_many');
Route::get('/accounts/{account}', [ShellController::class, 'account'])->name('desktop.account');
Route::post('/accounts/{account}/mailbox-state', [ShellController::class, 'rememberMailbox'])->name('desktop.account.mailbox_state');
Route::post('/accounts/{account}/unread', [ShellController::class, 'adjustUnread'])->name('desktop.account.unread');
Route::post('/accounts/{account}/check', [ShellController::class, 'checkAccount'])->name('desktop.account.check');
Route::post('/check-mail', [ShellController::class, 'checkAllMail'])->name('desktop.check_all');
Route::post('/accounts/{account}/message-window', [ShellController::class, 'messageWindow'])->name('desktop.account.message_window');
Route::get('/desktop/accounts/{account}/icon', [DesktopController::class, 'accountIcon'])->name('desktop.account.icon');
Route::get('/desktop/accounts/{account}/icon/{key}', [DesktopController::class, 'accountIconCandidate'])->name('desktop.account.icon.candidate');

Route::post('/desktop/window/toggle', [DesktopController::class, 'toggleWindow'])->name('desktop.window.toggle');
Route::post('/desktop/quit', [DesktopController::class, 'quit'])->name('desktop.quit');
Route::post('/desktop/open-external', [DesktopController::class, 'openExternal'])->name('desktop.open-external');
Route::post('/desktop/theme', [DesktopController::class, 'theme'])->name('desktop.theme');
Route::post('/desktop/zoom', [DesktopController::class, 'zoom'])->name('desktop.zoom');
Route::post('/desktop/zoom/apply', [DesktopController::class, 'applyZoom'])->name('desktop.zoom.apply');

Route::get('/settings', [SettingsController::class, 'index'])->name('desktop.settings');
Route::post('/settings', [SettingsController::class, 'update'])->name('desktop.settings.update');
Route::get('/settings/plugins', [SettingsController::class, 'plugins'])->name('desktop.settings.plugins');
Route::post('/settings/plugins', [SettingsController::class, 'updatePlugins'])->name('desktop.settings.plugins.update');
Route::post('/settings/poll', [SettingsController::class, 'poll'])->name('desktop.settings.poll');
Route::post('/settings/keychain/cleanup', [SettingsController::class, 'cleanupKeychain'])->name('desktop.settings.keychain_cleanup');
Route::post('/settings/keychain/open', [SettingsController::class, 'openCredentialStore'])->name('desktop.settings.keychain_open');
Route::post('/settings/reset', [SettingsController::class, 'resetApplication'])->name('desktop.settings.reset');
Route::post('/settings/cleanup-orphans', [SettingsController::class, 'cleanupOrphans'])->name('desktop.settings.cleanup_orphans');
Route::post('/settings/avatars/clear', [SettingsController::class, 'clearAvatarCache'])->name('desktop.settings.avatars.clear');
Route::post('/avatar-progress/position', [ShellController::class, 'saveAvatarProgressPosition'])->name('desktop.avatar_progress.position');
Route::post('/settings/open-log', [SettingsController::class, 'openLog'])->name('desktop.settings.open_log');
Route::post('/settings/devtools', [SettingsController::class, 'toggleDevTools'])->name('desktop.settings.devtools');
Route::post('/settings/check-update', [SettingsController::class, 'checkUpdate'])->name('desktop.settings.check_update');
Route::post('/notifications/position', [SettingsController::class, 'saveNotificationPosition'])->name('desktop.notifications.position');
Route::post('/settings/accounts/reorder', [SettingsController::class, 'reorderAccounts'])->name('desktop.settings.accounts.reorder');
Route::post('/settings/notifications/example', [SettingsController::class, 'exampleNotification'])->name('desktop.settings.notification_example');

Route::get('/settings/ldap', [\App\Http\Controllers\LdapController::class, 'index'])->name('desktop.ldap.index');
Route::get('/settings/ldap/new', [\App\Http\Controllers\LdapController::class, 'create'])->name('desktop.ldap.create');
Route::post('/settings/ldap/new', [\App\Http\Controllers\LdapController::class, 'store'])->name('desktop.ldap.store');
Route::post('/settings/ldap/reorder', [\App\Http\Controllers\LdapController::class, 'reorder'])->name('desktop.ldap.reorder');
Route::post('/settings/ldap/truststore', [\App\Http\Controllers\LdapController::class, 'truststore'])->name('desktop.ldap.truststore');
Route::post('/settings/ldap/truststore/remove', [\App\Http\Controllers\LdapController::class, 'removeTruststoreCa'])->name('desktop.ldap.truststore.remove');
Route::post('/settings/ldap/test', [\App\Http\Controllers\LdapController::class, 'test'])->name('desktop.ldap.test');
Route::get('/settings/ldap/{id}/edit', [\App\Http\Controllers\LdapController::class, 'edit'])->name('desktop.ldap.edit');
Route::post('/settings/ldap/{id}/cache/reset', [\App\Http\Controllers\LdapController::class, 'resetBookCache'])->name('desktop.ldap.cache.reset');
Route::post('/settings/ldap/{id}/cache', [\App\Http\Controllers\LdapController::class, 'bookCache'])->name('desktop.ldap.cache');
Route::post('/settings/ldap/{id}', [\App\Http\Controllers\LdapController::class, 'update'])->name('desktop.ldap.update');
Route::post('/settings/ldap/{id}/delete', [\App\Http\Controllers\LdapController::class, 'destroy'])->name('desktop.ldap.destroy');
Route::post('/settings/ldap/{id}/toggle', [\App\Http\Controllers\LdapController::class, 'toggle'])->name('desktop.ldap.toggle');

Route::get('/settings/transfer', [\App\Http\Controllers\SettingsTransferController::class, 'index'])->name('desktop.transfer.index');
Route::post('/settings/transfer/export', [\App\Http\Controllers\SettingsTransferController::class, 'export'])->name('desktop.transfer.export');
Route::post('/settings/transfer/import', [\App\Http\Controllers\SettingsTransferController::class, 'preview'])->name('desktop.transfer.preview');
Route::post('/settings/transfer/apply', [\App\Http\Controllers\SettingsTransferController::class, 'apply'])->name('desktop.transfer.apply');
Route::post('/settings/transfer/password-warning/ack', [\App\Http\Controllers\SettingsTransferController::class, 'acknowledgePasswordWarning'])->name('desktop.transfer.password_warning_ack');

Route::get('/about', [DesktopController::class, 'about'])->name('desktop.about');

Route::get('/.well-known/appspecific/com.chrome.devtools.json', fn () => response()->json((object) []));
