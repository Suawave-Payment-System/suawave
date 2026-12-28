<?php

$_['heading_title'] = 'Suawave';
$_['text_suawave'] = '<a href="https://suawave.com" target="_blank" rel="noopener"><img src="../extension/suawave/admin/view/image/suawave.png" alt="Suawave" title="Suawave" style="height: 32px; width: 32px;"/></a>';
$_['text_extension'] = 'Extensions';
$_['text_home'] = 'Home';
$_['text_success'] = 'Success: the settings were saved.';
$_['text_edit'] = 'Edit Suawave';
$_['text_intro'] = 'Enter the wallet that receives the money for each network you accept. One wallet is enough. Everything else is set up by the extension.';

$_['entry_status'] = 'Status';
$_['entry_title'] = 'Title at checkout';
$_['entry_test_mode'] = 'Test mode';

$_['help_title'] = 'Shown to the customer in the list of payment methods.';
$_['help_wallet'] = 'Leave empty if you do not accept this network.';
$_['help_test_mode'] = 'Runs the checkout on the Suawave test environment, no real money moves.';
$_['text_test_mode_notice'] = 'Test mode is on: payments run on the Suawave test environment with no real money. Turn it off before taking real payments.';
$_['text_key_retry'] = 'Suawave could not fetch its signing key yet, so the payment method is hidden at checkout. The shop retries in %d minute(s); check that it can reach https://api.suawave.com.';
$_['text_key_missing'] = 'Suawave could not fetch its signing key yet, so the payment method is hidden at checkout. Click Save to try again; check that the shop can reach https://api.suawave.com.';

$_['error_permission'] = 'Warning: you do not have permission to modify this extension.';
$_['error_warning'] = 'Warning: please check the wallet addresses.';
$_['error_wallet_tron'] = 'This is not a valid TRON address. Copy the whole address from your wallet: T followed by 33 characters, the checksum is checked.';
$_['error_wallet_bsc'] = 'This is not a valid BNB Smart Chain address. Copy the whole address from your wallet: 0x followed by 40 hexadecimal characters. A mixed upper and lower case address must match its checksum exactly, so do not retype or change the case of single letters.';
$_['error_wallet_eth'] = 'This is not a valid Ethereum address. Copy the whole address from your wallet: 0x followed by 40 hexadecimal characters. A mixed upper and lower case address must match its checksum exactly, so do not retype or change the case of single letters.';
$_['error_no_wallet'] = 'Enter at least one wallet address.';
$_['error_key_fetch'] = 'The settings were saved, but the Suawave signing key could not be fetched, so the payment method stays hidden at checkout. Check that the shop can reach https://api.suawave.com. The shop retries by itself in %d minute(s).';

$_['text_order_title'] = 'Suawave payment';
$_['text_order_none'] = 'The customer has not opened the Suawave payment step yet, so no deposit address exists for this order.';
$_['text_order_state'] = 'Status';
$_['text_order_coin'] = 'Coin';
$_['text_order_amount'] = 'Amount to pay';
$_['text_order_quote'] = 'Order total';
$_['text_order_received'] = 'Received so far';
$_['text_order_address'] = 'Deposit address';
$_['text_order_deadline'] = 'Pay before';
$_['text_order_payout'] = 'Paid out to';
$_['text_state_waiting'] = 'Waiting for the payment';
$_['text_state_detected'] = 'Deposit detected, waiting for confirmation';
$_['text_state_paid'] = 'Paid';
$_['text_state_closed'] = 'Payment window closed without a confirmed payment';
$_['text_state_superseded'] = 'Replaced by a newer deposit address';
