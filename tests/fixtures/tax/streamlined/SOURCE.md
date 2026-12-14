# Washington Streamlined fixture source

Retrieved from the official Streamlined Sales Tax Governing Board directories on 2026-09-01.

- Rate ZIP: `https://www.streamlinedsalestax.org/ratesandboundry/Rates/WAR2026Q4AUG27.zip`
  - ZIP SHA-256: `fb0d4514b4713057bc4d08f79184fb952ea9442b350bc65a2fb3c0214d7f23e1`
  - ZIP bytes: `58,577`
  - Full CSV SHA-256: `4bea49e09ab202b8dabfdefac1ed6ebfd10e636b5a6cb92a8a443a960ab8b5e1`
  - Full CSV bytes: `976,740`
- Boundary ZIP: `https://www.streamlinedsalestax.org/ratesandboundry/Boundary/WAB2026Q4AUG27.zip`
  - ZIP SHA-256: `1f0a383891fd8b37707fa8cf757fa491d14d2cc3b4b0cc02d3366eb1c13a6d65`
  - ZIP bytes: `19,643,331`
  - Full CSV SHA-256: `8c6c073f4ef37c3217930c78c6828f2236e179adc67bcd78968fce599fd24a64`
  - Full CSV bytes: `385,581,540`

The fixture contains only the exact official rows needed to prove state, city, special-district, address-range, secondary-unit, fractional-house-number, five-digit ZIP and ZIP+4 behavior. It also includes one expired malformed Washington row to prove historical defects are isolated while the same defect in a current or future row fails closed. The full government files remain at their official URLs and are not copied into the repository.

- `wa-rate-sample.csv`: 493 bytes; SHA-256 `9d2e19acd3e775ccfa52177c2a913ffc91ce5f4081aabfe7ddefb6d58bcaceec`
- `wa-boundary-sample.csv`: 931 bytes; SHA-256 `2288c66229604edf77f2ad5e24d1f43035327b8a39abe09fbc560e02cd8fe0a4`

Field interpretation follows the official `Technology Guide SST160.9`, Chapter 5, dated 2022-10-06: rate files have nine columns; boundary files use record types `A`, `4`, and `Z`, and calculations sum each individual jurisdiction rate referenced by a boundary row.
