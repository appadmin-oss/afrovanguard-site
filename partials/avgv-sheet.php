<?php /* The give sheet: one dialog for every way to pay on /give/ and on each appeal's
         page (give/appeal.php). Driven by assets/site/avgv.js; needs assets/site/avgv.css. */ ?>
<div class="avgv-scrim" data-avgv-scrim hidden></div>
<div class="avgv-sheet" role="dialog" aria-modal="true" aria-labelledby="avgv-pay-h" data-avgv-sheet hidden>
  <button type="button" class="avgv-x" data-avgv-close aria-label="Close">×</button>
  <form novalidate data-avgv-form>
    <span class="avgv-eyebrow" data-avgv-kicker>Give</span>
    <h2 id="avgv-pay-h" tabindex="-1" data-avgv-pay-item></h2>
    <fieldset class="avgv-mode" data-avgv-mode hidden>
      <legend class="av-sr">How would you like to give?</legend>
      <label><input type="radio" name="mode" value="units" checked><span data-avgv-mode-units>Whole items</span></label>
      <label><input type="radio" name="mode" value="amount"><span>Any amount</span></label>
    </fieldset>
    <div class="avgv-qty" data-avgv-units><span id="avgv-qty-l">How many?</span>
      <span class="avgv-stepper" role="group" aria-labelledby="avgv-qty-l"><button type="button" data-avgv-qty="-1" aria-label="Fewer">−</button><output class="av-num" data-avgv-qty-n aria-live="polite">1</output><button type="button" data-avgv-qty="1" aria-label="More">+</button></span></div>
    <label class="avgv-field" data-avgv-amount hidden><span>Amount in naira <small data-avgv-amount-hint></small></span><input type="text" inputmode="numeric" name="amount" autocomplete="off" aria-describedby="avgv-pay-err"></label>
    <ol class="avgv-plan avgv-plan--sheet" data-avgv-lines hidden></ol>
    <label class="avgv-field"><span>Your email <small>for the receipt</small></span><input type="email" name="email" autocomplete="email" placeholder="you@example.com" required aria-describedby="avgv-pay-err"></label>
    <label class="avgv-field"><span>Your name <small>optional, so we can thank you properly</small></span><input type="text" name="name" autocomplete="name"></label>
    <p class="avgv-err" id="avgv-pay-err" role="alert" data-avgv-err hidden></p>
    <button type="submit" class="avgv-go" data-avgv-go><span data-avgv-go-idle>Give <span class="av-num" data-avgv-amt></span></span><span data-avgv-go-busy hidden>Opening the card form…</span></button>
    <span class="avgv-fine">Card, bank transfer and USSD · Secured by Paystack · You stay on this page</span>
  </form>
  <div class="avgv-done" data-avgv-done hidden>
    <span class="avgv-tick" aria-hidden="true">✓</span>
    <h2 tabindex="-1" data-avgv-done-h>Thank you</h2>
    <p data-avgv-done-p></p>
    <ul class="avgv-done-lines" data-avgv-done-lines hidden></ul>
    <button type="button" class="avgv-btn avgv-btn--ghost" data-avgv-finish>Done</button>
  </div>
</div>
