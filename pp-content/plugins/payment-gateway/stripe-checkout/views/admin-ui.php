<?php
    // A copy of this gateway runs this same code under its own slug and settings,
    // so everything here reads and saves against the copy, not the original.
    $plugin_slug = pp_current_gateway_slug('stripe-checkout');
    $plugin_info = pp_get_plugin_info($plugin_slug);
    $settings = pp_get_plugin_setting($plugin_slug);

    // Which Stripe method this gateway offers. Empty / "auto" keeps today's behaviour:
    // Stripe shows every method enabled in the dashboard for the currency. A specific
    // value locks the hosted page to that one method, so a copy can be a single tile.
    $stripe_methods = [
        ''              => 'Let Stripe decide (all enabled methods)',
        'card'          => 'Card',
        'upi'           => 'UPI',
        'link'          => 'Link',
        'ideal'         => 'iDEAL',
        'bancontact'    => 'Bancontact',
        'blik'          => 'BLIK',
        'p24'           => 'Przelewy24 (P24)',
        'sepa_debit'    => 'SEPA Direct Debit',
        'klarna'        => 'Klarna',
        'alipay'        => 'Alipay',
        'cashapp'       => 'Cash App Pay',
        'us_bank_account' => 'US bank account (ACH)',
    ];
    $stripe_method = (string) ($settings['stripe_method'] ?? '');
    if (!array_key_exists($stripe_method, $stripe_methods)) {
        $stripe_method = '';
    }

    // Every amount on this screen is in the gateway currency, which the merchant can change.
    $gateway_currency = pp_normalize_currency_code($settings['currency'] ?? '');
    if ($gateway_currency === '') {
        $gateway_currency = 'USD';
    }
    $gateway_currency = htmlspecialchars($gateway_currency);
?>

<form id="smtpSettingsForm" method="post" action="" enctype="multipart/form-data">
    <!-- Page Header -->
    <div class="page-header">
      <div class="row align-items-end">
        <div class="col-sm mb-2 mb-sm-0">
          <h1 class="page-header-title">Edit Gateway</h1>
        </div>
      </div>
    </div>

    <div class="row justify-content-center">
      <div class="col-lg-8">
        <div class="d-grid gap-3 gap-lg-5">
          <!-- Card -->
          <div class="card">
            <div class="card-header">
              <h2 class="card-title h4">Gateway Information</h2>
            </div>

            <!-- Body -->
            <div class="card-body">
                <input type="hidden" name="action" value="plugin_update-submit">
                <input type="hidden" name="plugin_slug" value="<?php echo $plugin_slug?>">
                
                <div class="row mb-4">
                  <div class="col-sm-6">
                    <label for="host" class="col-sm-12 col-form-label form-label">Name</label>
                    <div class="input-group">
                        <input type="text" class="form-control" name="name" id="name" value="<?= htmlspecialchars($settings['name'] ?? $plugin_info['plugin_name']) ?>" readonly>
                    </div>
                    <div class="text-secondary mt-2"> </div>
                  </div>
                  <div class="col-sm-6">
                    <label for="display_name" class="col-sm-12 col-form-label form-label">Display name</label>
                    <div class="input-group">
                        <input type="text" class="form-control" name="display_name" id="display_name" value="<?= htmlspecialchars($settings['display_name'] ?? $plugin_info['plugin_name']) ?>">
                    </div>
                    <div class="text-secondary mt-2">The name shown on the checkout page for this gateway.</div>
                  </div>
                </div>

                <div class="row mb-4">
                  <div class="col-sm-12">
                    <label for="custom_icon" class="col-sm-12 col-form-label form-label">Checkout icon</label>
                    <input type="file" class="form-control" name="custom_icon" id="custom_icon" accept="image/png,image/jpeg,image/webp">
                    <div class="text-secondary mt-2">PNG, JPG or WEBP, under 5MB. Leave empty to keep the Stripe logo. Upload a method logo (UPI, card...) to make this gateway its own checkout tile.</div>
                    <?php if (!empty($settings['custom_icon'])): ?>
                      <img src="<?= htmlspecialchars($settings['custom_icon']) ?>" alt="Current icon" style="max-width:120px;margin-top:10px;border-radius:8px">
                    <?php endif; ?>
                  </div>
                </div>

                <div class="row mb-4">
                  <div class="col-sm-6">
                    <label for="min_amount" class="col-sm-12 col-form-label form-label">Min amount</label>
                    <div class="input-group">
                        <span class="input-group-text" id="basic-addon1"><?= $gateway_currency ?></span>
                        <input type="text" class="form-control" name="min_amount" id="min_amount" value="<?= htmlspecialchars($settings['min_amount'] ?? '0') ?>">
                    </div>
                    <div class="text-secondary mt-2"> </div>
                  </div>
                  <div class="col-sm-6">
                    <label for="max_amount" class="col-sm-12 col-form-label form-label">Max amount</label>
                    <div class="input-group">
                        <span class="input-group-text" id="basic-addon1"><?= $gateway_currency ?></span>
                        <input type="text" class="form-control" name="max_amount" id="max_amount" value="<?= htmlspecialchars($settings['max_amount'] ?? '0') ?>">
                    </div>
                    <div class="text-secondary mt-2"> </div>
                  </div>
                </div>
                
                <div class="row mb-4">
                  <div class="col-sm-6">
                    <label for="fixed_charge" class="col-sm-12 col-form-label form-label">Fixed charge</label>
                    <div class="input-group">
                        <span class="input-group-text" id="basic-addon1"><?= $gateway_currency ?></span>
                        <input type="text" class="form-control" name="fixed_charge" id="fixed_charge" value="<?= htmlspecialchars($settings['fixed_charge'] ?? '0') ?>">
                    </div>
                    <div class="text-secondary mt-2"> </div>
                  </div>
                    
                  <div class="col-sm-6">
                    <label for="percent_charge" class="col-sm-12 col-form-label form-label">Percent charge</label>
                    <div class="input-group">
                        <span class="input-group-text" id="basic-addon1">%</span>
                        <input type="text" class="form-control" name="percent_charge" id="percent_charge" value="<?= htmlspecialchars($settings['percent_charge'] ?? '0') ?>">
                    </div>
                    <div class="text-secondary mt-2"> </div>
                  </div>
                  
                  <div class="col-sm-6">
                    <label for="status" class="col-sm-12 col-form-label form-label">Status</label>
                    <div class="input-group">
                      <select class="form-control" name="status" id="status">
                        <?php $status_gateway = isset($settings['status']) ? strtolower($settings['status']) : ''; ?>
                        <option value="disable" <?php echo ($status_gateway === 'disable') ? 'selected' : ''; ?>>Disable</option>
                        <option value="enable" <?php echo ($status_gateway === 'enable') ? 'selected' : ''; ?>>Enable</option>
                      </select>
                    </div>
                    <div class="text-secondary mt-2"> </div>
                  </div>
                  
                  <div class="col-sm-6">
                    <label for="status" class="col-sm-12 col-form-label form-label">Category</label>
                    <div class="input-group">
                      <input type="text" class="form-control" name="category" id="category" value="International" readonly>
                    </div>
                    <div class="text-secondary mt-2"> </div>
                  </div>
                  
                  <div class="col-sm-6">
                    <label for="currency" class="col-sm-12 col-form-label form-label">Currency</label>
                    <div class="input-group">
                      <input type="text" class="form-control" name="currency" id="currency" value="<?= $gateway_currency ?>" readonly>
                    </div>
                    <div class="text-secondary mt-2"> </div>
                    <div class="text-secondary mt-2">Stripe can only charge the currencies it supports. Any other currency has to be converted into one of them, or this gateway stays hidden on that checkout.</div>
                  </div>
                </div>
            </div>
            <!-- End Body -->
          </div>
          
          
          <div class="card">
            <div class="card-header">
              <h2 class="card-title h4">Configuration</h2>
            </div>

            <!-- Body -->
            <div class="card-body">
                <div class="row mb-4">
                  <div class="col-sm-6">
                    <label for="stripe_secret_key" class="col-sm-12 col-form-label form-label">Stripe Secret Key</label>
                    <div class="input-group">
                        <input type="text" class="form-control" name="stripe_secret_key" id="stripe_secret_key" value="<?= htmlspecialchars($settings['stripe_secret_key'] ?? '') ?>">
                    </div>
                    <div class="text-secondary mt-2"> </div>
                  </div>

                  <div class="col-sm-6">
                    <label for="stripe_webhook_secret" class="col-sm-12 col-form-label form-label">Stripe Webhook Secret</label>
                    <div class="input-group">
                        <input type="text" class="form-control" name="stripe_webhook_secret" id="stripe_webhook_secret" value="<?= htmlspecialchars($settings['stripe_webhook_secret'] ?? '') ?>">
                    </div>
                    <div class="text-secondary mt-2"> </div>
                  </div>
                  

                  <div class="col-sm-6">
                    <label for="stripe_method" class="col-sm-12 col-form-label form-label">Payment method</label>
                    <div class="input-group">
                      <select class="form-control" name="stripe_method" id="stripe_method">
                        <?php foreach ($stripe_methods as $method_value => $method_label): ?>
                        <option value="<?= htmlspecialchars($method_value) ?>" <?= ($stripe_method === $method_value) ? 'selected' : '' ?>><?= htmlspecialchars($method_label) ?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <div class="text-secondary mt-2"> </div>
                  </div>
                </div>
                <div class="row">
                  <div class="col-sm-12">
                    <div class="text-secondary">Leave this on <strong>Let Stripe decide</strong> to show every method enabled in your Stripe dashboard for the currency being charged. Pick a single method to make this gateway a one-method tile (for example a "UPI" entry that opens Stripe straight into UPI) &mdash; copy the gateway once per method you want to show separately. A method still only appears when it is enabled in your dashboard and valid for the gateway's currency.</div>
                  </div>
                </div>
            </div>
            <!-- End Body -->
          </div>

          <div class="card">
            <div class="card-header">
              <h2 class="card-title h4">Webhook</h2>
            </div>

            <!-- Body -->
            <div class="card-body">
                <p class="text-secondary mb-3">Without this, a payment is only recorded when the customer's browser comes back from Stripe. Closed tabs and dropped connections would leave a paid transaction unpaid here. Add the endpoint below in the Stripe dashboard (Developers &rarr; Webhooks &rarr; Add endpoint), select the two events, then paste the endpoint's signing secret into the field above.</p>

                <div class="row mb-4">
                  <div class="col-sm-12">
                    <label for="stripe_webhook_url" class="col-sm-12 col-form-label form-label">Endpoint URL</label>
                    <div class="input-group">
                        <input type="text" class="form-control" id="stripe_webhook_url" value="<?= htmlspecialchars(pp_get_site_url() . '/webhook/' . $plugin_slug) ?>" readonly onclick="this.select()">
                    </div>
                    <div class="text-secondary mt-2">Click to select the whole URL.</div>
                  </div>
                </div>

                <div class="row">
                  <div class="col-sm-12">
                    <label class="col-sm-12 col-form-label form-label">Events to send</label>
                    <div class="text-secondary">
                      <code>checkout.session.completed</code><br>
                      <code>checkout.session.async_payment_succeeded</code>
                    </div>
                    <div class="text-secondary mt-2">Other events are acknowledged and ignored.</div>
                  </div>
                </div>
            </div>
            <!-- End Body -->
          </div>

          <div id="ajaxResponse"></div>

          <button type="submit" class="btn btn-primary btn-primary-add" style=" max-width: 150px; ">Save Settings</button>
          <!-- End Card -->
        <div id="stickyBlockEndPoint"></div>
      </div>
    </div>
</form>


        
<script>
    $(document).ready(function() {
        $('#smtpSettingsForm').on('submit', function(e) {
            e.preventDefault();
    
            document.querySelector(".btn-primary-add").innerHTML = '<div class="spinner-border text-light spinner-border-sm" role="status"> <span class="visually-hidden">Loading...</span> </div>';
    
            $.ajax({
                url: $(this).attr('action'),
                type: 'POST',
                data: new FormData(this),
                processData: false,
                contentType: false,
                dataType: 'json',
                success: function(response) {
                    document.querySelector(".btn-primary-add").innerHTML = 'Save Settings';
                    
                    if(response.status) {
                        $('#ajaxResponse').addClass('alert alert-success mb-3').html(response.message);
                    } else {
                        $('#ajaxResponse').addClass('alert alert-danger mb-3').html(response.message);
                    }
                },
                error: function() {
                    $('#ajaxResponse').addClass('alert alert-danger').html('An error occurred. Please try again.');
                }
            });
        });
    });
</script>