# Tax and Checkout Problems

Fixes for tax that is missing, wrong, or different from what a buyer expected. Set-up steps are in [Currency and Tax Settings](../payments-checkout/currency-tax-config.md).

## No tax is added at checkout

- Check **Enable tax** is on in the **Tax** tab.
- Check the buyer's place has a rate, or that the site rate is above 0. The buyer's billing address picks the rate: a state rate first, then the country rate, then the site rate.
- Check whether the buyer is tax exempt. An exempt buyer's checkout and orders say "Tax exempt". You set this on their user profile.
- On WooCommerce, Easy Digital Downloads or FluentCart **[PRO]**, the store taxes catalog orders with its own tax settings. The **Tax** tab covers milestone phases and extensions there.

## A buyer paid less than the price on the service page

With **Prices include tax** on, a buyer who owes no tax pays the price without the tax inside it: a tax-exempt buyer, an EU reverse charge, or a buyer in a country whose rate is 0%. The order shows the difference as "Tax not charged".

## A rate I added was not saved

After saving, a message names each rate that could not be saved: "These rates were not saved: ...". A rate needs:

- a country from the list;
- a state code of 1 to 3 letters (NY, ON, NSW), not the state's name, or **All of the country**;
- a rate from 0 to 100;
- no second row for the same place.

Correct the rows named and save again. The other rows were saved.

## An EU business buyer was charged VAT

The reverse charge only applies when all of these are true:

- your **Business details** (on the **Tax** tab) say which EU country your business is registered in;
- the buyer is in a different EU country;
- the buyer's VAT number passes the format check and the EU's VIES check.

If the number fails, the buyer sees "The VAT number is not valid, so tax is charged." and pays VAT. Ask them to check the number: it must start with the country code of their billing country (EL for Greece), for example FR12345678901. Spaces, dots and dashes are ignored.

## "The VAT number could not be verified"

The EU VAT service (VIES) did not answer. The sale goes ahead as a reverse charge, and the order records that the number could not be verified, so you can check it later. VIES is often down for a few minutes at a time.

## "Too many VAT number checks"

A buyer checked several numbers in a short time. They can try again after a few minutes.

## The total changed while the buyer was paying

If you change a tax rate while a buyer is on the checkout page, the payment is stopped before anything is charged and the new total is shown. The buyer reviews it and pays again. A buyer is always charged the total they see.

## An invoice shows the wrong buyer details

Open the order in admin and use **Edit billing details**. The invoice is marked "Revised" with the date; the amount and the tax never change. To change what the buyer's next orders use, edit **Billing details** on their user profile.

## Related

- [Currency and Tax Settings](../payments-checkout/currency-tax-config.md)
- [Payments and Payouts Problems](03-payments-and-payouts.md)
