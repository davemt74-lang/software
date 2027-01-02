// Navigate through controls a paired phone user can actually see. Wait for
// approval before the first tap and for the app panel before the next one.
export async function openPhoneApp(page,app,key) {
  const activate = button => key ? button.press(key) : button.click();
  await page.locator('#phone-tab-connection').waitFor();
  const home=page.locator('#phone-home-grid');
  if(!await home.isVisible())await activate(page.locator('.phone-header [data-phone-open="home"]'));
  await home.waitFor();
  if(app==='home')return;
  await activate(home.locator('[data-app="'+app+'"]'));
  await page.locator(app==='location'?'#phone-location-page':'#phone-'+app).waitFor();
}
