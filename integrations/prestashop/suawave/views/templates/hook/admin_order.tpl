<div class="card mt-2" id="suawave-admin-order">
  <div class="card-header">
    <h3 class="card-header-title"><img src="{$module_dir|escape:'htmlall':'UTF-8'}views/img/checkout.png" alt="" width="20" height="20" style="vertical-align:middle;margin-right:6px">{l s='Suawave payment' d='Modules.Suawave.Admin'}</h3>
  </div>
  <div class="card-body">
    <p>
      <strong>
        {if $suawave_state == 'paid'}{l s='Paid' d='Modules.Suawave.Admin'}
        {elseif $suawave_state == 'detected'}{l s='Transfer detected, waiting for confirmations' d='Modules.Suawave.Admin'}
        {elseif $suawave_state == 'waiting'}{l s='Waiting for the payment' d='Modules.Suawave.Admin'}
        {else}{l s='Payment window closed without a confirmed payment' d='Modules.Suawave.Admin'}{/if}
      </strong>
    </p>
    <dl class="mb-0">
      <dt>{l s='Coin' d='Modules.Suawave.Admin'}</dt>
      <dd>{$suawave_coin|escape:'htmlall':'UTF-8'}</dd>
      <dt>{l s='Amount' d='Modules.Suawave.Admin'}</dt>
      <dd>{$suawave_amount|escape:'htmlall':'UTF-8'}{if $suawave_quote} ({$suawave_quote|escape:'htmlall':'UTF-8'}){/if}</dd>
      <dt>{l s='Received' d='Modules.Suawave.Admin'}</dt>
      <dd>{$suawave_received|escape:'htmlall':'UTF-8'}</dd>
      <dt>{l s='Deposit address' d='Modules.Suawave.Admin'}</dt>
      <dd><code style="word-break:break-all">{$suawave_address|escape:'htmlall':'UTF-8'}</code></dd>
      {if $suawave_deadline}
      <dt>{l s='Pay before' d='Modules.Suawave.Admin'}</dt>
      <dd>{$suawave_deadline|escape:'htmlall':'UTF-8'}</dd>
      {/if}
      <dt>{l s='Paid out to' d='Modules.Suawave.Admin'}</dt>
      <dd><code style="word-break:break-all">{$suawave_payout|escape:'htmlall':'UTF-8'}</code></dd>
    </dl>
  </div>
</div>
