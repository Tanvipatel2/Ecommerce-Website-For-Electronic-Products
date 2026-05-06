p</div> <!-- /wrap -->

<footer class="siteFooter">
  <div class="footerWrap">

    <!-- ✅ DELETED: footerTop (brandBlock + newsBlock) -->

    <div class="footerGrid">
      <div class="col">
        <div class="colTitle">Shop</div>
        <a class="fLink" href="/demo_u1/sdp-electroshop/user/products.php">All Products</a>
        <a class="fLink" href="/demo_u1/sdp-electroshop/user/cart.php">Cart</a>
        <a class="fLink" href="/demo_u1/sdp-electroshop/user/orders.php">Orders</a>
        <a class="fLink" href="/demo_u1/sdp-electroshop/pages/faq.php">Help Center</a>
      </div>

      <div class="col">
        <div class="colTitle">Help</div>
        <a class="fLink" href="/demo_u1/sdp-electroshop/pages/shipping.php">Shipping & Delivery</a>
        <a class="fLink" href="/demo_u1/sdp-electroshop/pages/payment_options.php">Payment Options</a>
        <a class="fLink" href="/demo_u1/sdp-electroshop/pages/warranty.php">Warranty</a>
        <a class="fLink" href="/demo_u1/sdp-electroshop/pages/faq.php">FAQs</a>
      </div>

      <div class="col">
        <div class="colTitle">Company</div>
        <a class="fLink" href="/demo_u1/sdp-electroshop/pages/about.php">About</a>
        <a class="fLink" href="/demo_u1/sdp-electroshop/pages/careers.php">Careers</a>
        <a class="fLink" href="/demo_u1/sdp-electroshop/pages/press.php">Press</a>
        <a class="fLink" href="/demo_u1/sdp-electroshop/pages/partner.php">Partner with us</a>
      </div>

      <div class="col">
        <div class="colTitle">Contact</div>
        <div class="contactLine"><span class="k">Support:</span> <a class="fLink inline" href="/demo_u1/sdp-electroshop/pages/contect.php">Contact page</a></div>
        <div class="contactLine"><span class="k">Email:</span> <a class="fLink inline" href="mailto:support@sdp-electroshop.test">support@electrocart.test</a></div>
        <div class="contactLine"><span class="k">Phone:</span> <a class="fLink inline" href="tel:+910000000000">+91 1245967810</a></div>
        <div class="contactLine"><span class="k">City:</span> Ahmedabad, Gujarat</div>
      </div>
    </div>

    <div class="footerBottom">
      <div class="copy">© <?= date('Y') ?>ElecroCart. All rights reserved.</div>
      <div class="bottomLinks">
        <a href="/demo_u1/sdp-electroshop/pages/privacy.php" class="bLink">Privacy</a>
        <span class="sep">•</span>
        <a href="/demo_u1/sdp-electroshop/pages/terms.php" class="bLink">Terms</a>
        <span class="sep">•</span>
        <a href="/demo_u1/sdp-electroshop/pages/refund.php" class="bLink">Refund</a>
      </div>
    </div>

  </div>
</footer>

<style>
  /* ✅ same background as header */
  :root{
    --dark:#A1B2A8;
    --darkLine:rgba(11,18,32,.14);
    --darkText:rgba(11,18,32,.92);
    --darkMuted:rgba(11,18,32,.70);
  }

  .siteFooter{
    margin-top:26px;
    border-top:1px solid var(--darkLine);
    background: var(--dark);
    backdrop-filter:none;
  }

  .footerWrap{
    max-width:1280px;
    margin:0 auto;
    padding:18px 16px 16px;
    color: var(--darkMuted);
  }

  .footerGrid{
    display:grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap:14px;
    padding:10px 0 16px;
    border-bottom:1px solid var(--darkLine);
  }
  @media(max-width:980px){.footerGrid{grid-template-columns:repeat(2,minmax(0,1fr))}}
  @media(max-width:520px){.footerGrid{grid-template-columns:1fr}}

  .colTitle{
    font-weight:1000;
    color: var(--darkText);
    margin-bottom:10px;
    font-size:13.5px;
  }

  .fLink{
    display:block;
    text-decoration:none;
    color: rgba(11,18,32,.78);
    padding:8px 0;
    font-size:12.8px;
    transition: color .15s ease, transform .15s ease;
    font-weight:900;
  }
  .fLink:hover{color: rgba(11,18,32,.92); transform: translateX(2px);}
  .fLink.inline{display:inline;padding:0}

  .contactLine{
    padding:7px 0;
    font-size:12.8px;
    color: rgba(11,18,32,.78);
    line-height:1.5;
    font-weight:900;
  }
  .contactLine .k{color: rgba(11,18,32,.60); font-weight:1000}

  .footerBottom{
    display:flex;
    justify-content:space-between;
    gap:12px;
    flex-wrap:wrap;
    padding-top:14px;
    font-size:12px;
    color: rgba(11,18,32,.70);
  }
  .copy{font-weight:1000;color: rgba(11,18,32,.86);}

  .bottomLinks{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
  .bLink{
    color: rgba(11,18,32,.74);
    text-decoration:none;
    font-weight:1000;
  }
  .bLink:hover{color: rgba(11,18,32,.92); text-decoration: underline;}
  .sep{opacity:.6}

  /* ✅ keep lightPage same as header too */
  body.lightPage .siteFooter{
    background: var(--dark) !important;
    border-top:1px solid var(--darkLine) !important;
    backdrop-filter:none !important;
  }
</style>

</body>
</html>