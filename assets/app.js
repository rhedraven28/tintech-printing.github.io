let cart=[];
function addToCart(id,name,price,mode='fixed'){
 if(mode==='sqft'){
  const w=Number(prompt('Enter width in FEET (ft):','')); if(!Number.isFinite(w)||w<=0)return;
  const h=Number(prompt('Enter height in FEET (ft):','')); if(!Number.isFinite(h)||h<=0)return;
  const areaSqft=w*h; cart.push({id,name,price,qty:1,width_ft:w,height_ft:h,area_sqft:areaSqft,description:`Size: ${w} ft × ${h} ft = ${areaSqft.toFixed(2)} sq ft`});
 }else{let found=cart.find(x=>x.id===id);if(found)found.qty+=1;else cart.push({id,name,price,qty:1});}
 renderCart();
}
function addCustomItem(){
 const name=document.getElementById('customName')?.value.trim();
 const description=document.getElementById('customDescription')?.value.trim()||'';
 const price=Number(document.getElementById('customPrice')?.value||0);
 const qty=Number(document.getElementById('customQty')?.value||1);
 if(!name||price<=0||qty<=0){alert('Enter item name, valid price and quantity.');return;}
 cart.push({id:0,name,description,price,qty});
 ['customName','customDescription','customPrice'].forEach(id=>{const e=document.getElementById(id);if(e)e.value='';});
 renderCart();
}
function renderCart(){
 const box=document.getElementById('cartItems');if(!box)return;box.innerHTML='';
 if(!cart.length)box.innerHTML='<div class="empty">Your cart is empty.</div>';
 cart.forEach((x,i)=>{
  const row=document.createElement('div');row.className='cart-line';
  const title=document.createElement('div');const b=document.createElement('b');b.textContent=x.name;title.appendChild(b);
  const sm=document.createElement('small');sm.textContent=(x.description?x.description+' · ':'')+'₱'+Number(x.price).toFixed(2)+(x.area_sqft?' / sqft':' each');title.appendChild(sm);
  const qty=document.createElement('label');qty.className='qty-select';qty.textContent='Quantity';const q=document.createElement('input');q.type='number';q.min='0.01';q.step='0.01';q.inputMode='decimal';q.value=x.qty;q.setAttribute('aria-label','Quantity for '+x.name);q.onchange=()=>{const v=Number(q.value);if(!Number.isFinite(v)||v<=0){q.value=x.qty;return;}x.qty=v;renderCart();};qty.appendChild(q);
  const rm=document.createElement('button');rm.type='button';rm.className='cart-remove';rm.textContent='×';rm.setAttribute('aria-label','Remove '+x.name+' from current sale');rm.title='Remove item';rm.onclick=()=>{cart.splice(i,1);renderCart();};
  const lineTotal=x.qty*x.price*(x.area_sqft||1);row.append(title,q,document.createTextNode('₱'+lineTotal.toFixed(2)),rm);box.appendChild(row);
 });
 const sub=cart.reduce((a,x)=>a+x.qty*x.price*(x.area_sqft||1),0),discInput=Math.max(0,Number(document.getElementById('discount')?.value||0)),mode=document.getElementById('discountMode')?.value||'amount',disc=mode==='percent'?sub*Math.min(100,discInput)/100:Math.min(sub,discInput),total=Math.max(0,sub-disc);
 document.getElementById('subtotal').textContent='₱'+sub.toFixed(2);const da=document.getElementById('discountAmount');if(da)da.textContent='₱'+disc.toFixed(2);document.getElementById('total').textContent='₱'+total.toFixed(2);
 const paid=document.getElementById('paid');if(paid)paid.min=total;
}
function clearCart(){cart=[];renderCart();}
function prepareCheckout(){
 if(!cart.length){alert('Add at least one item.');return false;}
 document.getElementById('cartJson').value=JSON.stringify(cart);
 const total=Number(document.getElementById('total').textContent.replace(/[₱,]/g,'')),paid=Number(document.getElementById('paid').value||0);
 if(paid<total){alert('Amount paid is not enough.');return false;}return confirm('Complete this sale and open the printable receipt?');
}
function editJob(id,title,description,qty,total,purchaseOrder='',payBefore=''){
 const t=prompt('Edit job title / item list:',title);if(t===null)return;
 const d=prompt('Edit item description:',description);if(d===null)return;
 const q=prompt('Quantity:',qty);if(q===null||Number(q)<=0)return;
 const v=prompt('Updated total price (cannot be lower than amount already paid):',total);if(v===null||Number(v)<0)return;
 document.getElementById('jobId').value=id;document.getElementById('jobTitle').value=t;document.getElementById('jobDescription').value=d;document.getElementById('jobQuantity').value=q;document.getElementById('jobTotal').value=v;const po=prompt('Purchase Order No. (leave blank if none):',purchaseOrder||'');if(po===null)return;const pay=prompt('Pay on or Before date (YYYY-MM-DD, leave blank if none):',payBefore||'');if(pay===null)return;document.getElementById('jobPurchaseOrder').value=po;document.getElementById('jobPayBefore').value=pay;document.getElementById('editJobForm').submit();
}
function filterPosProducts(){const q=(document.getElementById('productSearch')?.value||'').toLowerCase();const cat=(document.getElementById('productCategory')?.value||'all').toLowerCase();const tiles=[...document.querySelectorAll('.product-tile')];tiles.sort((a,b)=>{const ca=a.dataset.category||'',cb=b.dataset.category||'';return ca.localeCompare(cb)||a.querySelector('b').textContent.localeCompare(b.querySelector('b').textContent);}).forEach(t=>document.getElementById('productGrid')?.appendChild(t));tiles.forEach(t=>{const matchCat=cat==='all'||t.dataset.category===cat;const matchSearch=(t.dataset.search||'').includes(q);t.style.display=matchCat&&matchSearch?'flex':'none';});}
document.getElementById('productSearch')?.addEventListener('input',filterPosProducts);document.getElementById('productCategory')?.addEventListener('change',filterPosProducts);filterPosProducts();
renderCart();

// Quotation builder: product-backed and custom lines, with sqft pricing kept separate from quantity.
let quoteLines=[];
function quoteMoney(v){return '₱'+Number(v||0).toFixed(2);}
function qLineKey(x){return [Number(x.id||0),String(x.name||'').trim().toLowerCase(),String(x.description||'').trim().toLowerCase(),Number(x.price||0),Number(x.width_ft||0),Number(x.height_ft||0)].join('|');}
function addQuoteProduct(){
 const sel=document.getElementById('quoteProduct'),o=sel?.selectedOptions[0];if(!o||!o.value){alert('Select a product or service first.');return;}
 const mode=o.dataset.mode||'fixed',qty=Number(document.getElementById('quoteProductQty').value||1);if(qty<=0){alert('Quantity must be greater than zero.');return;}
 let w=null,h=null,desc='';if(mode==='sqft'){w=Number(document.getElementById('quoteWidth').value||0);h=Number(document.getElementById('quoteHeight').value||0);if(w<=0||h<=0){alert('Enter width and height in feet.');return;}desc=`Size: ${w} ft × ${h} ft = ${(w*h).toFixed(2)} sqft`;}
 const item={id:Number(o.value),name:o.dataset.name,description:desc,price:Number(o.dataset.price),qty,width_ft:w,height_ft:h,mode};const key=qLineKey(item),existing=quoteLines.find(x=>qLineKey(x)===key);if(existing)existing.qty+=qty;else quoteLines.push(item);renderQuoteLines();
}
function addQuoteCustom(){const name=document.getElementById('quoteCustomName').value.trim(),description=document.getElementById('quoteCustomDescription').value.trim(),price=Number(document.getElementById('quoteCustomPrice').value||0),qty=Number(document.getElementById('quoteCustomQty').value||1);if(!name||price<=0||qty<=0){alert('Enter custom item name, valid price and quantity.');return;}const item={id:0,name,description,price,qty,mode:'fixed'},key=qLineKey(item),existing=quoteLines.find(x=>qLineKey(x)===key);if(existing)existing.qty+=qty;else quoteLines.push(item);['quoteCustomName','quoteCustomDescription','quoteCustomPrice'].forEach(id=>document.getElementById(id).value='');renderQuoteLines();}
function renderQuoteLines(){
 const box=document.getElementById('quoteItemRows');if(!box)return;let total=0;box.innerHTML='';if(!quoteLines.length){box.innerHTML='<p class="muted">No items added yet.</p>';document.getElementById('quoteGrandTotal').textContent=quoteMoney(0);const ss=document.getElementById('quoteSubtotal'),dd=document.getElementById('quoteDiscountAmount');if(ss)ss.textContent=quoteMoney(0);if(dd)dd.textContent=quoteMoney(0);return;}
 const table=document.createElement('table');table.innerHTML='<tr><th>Item / Description</th><th>Qty</th><th>Price</th><th>Amount</th><th></th></tr>';
 quoteLines.forEach((x,i)=>{const area=x.mode==='sqft'&&x.width_ft&&x.height_ft?x.width_ft*x.height_ft:1,line=x.qty*x.price*area;total+=line;const tr=document.createElement('tr');const itemCell=document.createElement('td');const name=document.createElement('input');name.value=x.name;name.setAttribute('aria-label','Item name');name.onchange=()=>{x.name=name.value.trim();};itemCell.appendChild(name);const description=document.createElement('input');description.value=x.description||'';description.placeholder='Description / size';description.setAttribute('aria-label','Item description');description.onchange=()=>{x.description=description.value;};itemCell.appendChild(description);tr.appendChild(itemCell);
 const qcell=document.createElement('td'),qty=document.createElement('input');qty.type='number';qty.min='.01';qty.step='.01';qty.value=x.qty;qty.style.width='75px';qty.onchange=()=>{const v=Number(qty.value);if(v>0){x.qty=v;renderQuoteLines();}};qcell.appendChild(qty);tr.appendChild(qcell);
 const pcell=document.createElement('td'),price=document.createElement('input');price.type='number';price.min='.01';price.step='.01';price.value=x.price;price.style.width='95px';price.onchange=()=>{const v=Number(price.value);if(v>0){x.price=v;renderQuoteLines();}};pcell.appendChild(price);if(x.mode==='sqft'){const dims=document.createElement('small');dims.textContent='per sqft · '+(x.width_ft||0)+' × '+(x.height_ft||0)+' ft';pcell.appendChild(dims);}tr.appendChild(pcell);
 const amount=document.createElement('td');amount.textContent=quoteMoney(line);tr.appendChild(amount);const action=document.createElement('td'),remove=document.createElement('button');remove.type='button';remove.className='btn small danger';remove.textContent='Remove';remove.onclick=()=>{quoteLines.splice(i,1);renderQuoteLines();};action.appendChild(remove);tr.appendChild(action);table.appendChild(tr);
 });box.appendChild(table);const di=Number(document.getElementById('quoteDiscount')?.value||0),dm=document.getElementById('quoteDiscountMode')?.value||'amount',discount=dm==='percent'?total*Math.min(100,Math.max(0,di))/100:Math.min(total,Math.max(0,di));const ss=document.getElementById('quoteSubtotal'),dd=document.getElementById('quoteDiscountAmount');if(ss)ss.textContent=quoteMoney(total);if(dd)dd.textContent=quoteMoney(discount);document.getElementById('quoteGrandTotal').textContent=quoteMoney(Math.max(0,total-discount));
}
function prepareQuotation(){if(!quoteLines.length){alert('Add at least one item to the quotation.');return false;}const form=document.getElementById('quotationForm');if(form?.dataset.submitted==='1')return false;document.getElementById('quotationItemsJson').value=JSON.stringify(quoteLines);if(form)form.dataset.submitted='1';const btn=form?.querySelector('button[type=submit],button:not([type])');if(btn){btn.disabled=true;btn.textContent='Saving...';}return true;}
document.getElementById('quoteProduct')?.addEventListener('change',e=>{const sqft=e.target.selectedOptions[0]?.dataset.mode==='sqft';document.getElementById('quoteWidthWrap').hidden=!sqft;document.getElementById('quoteHeightWrap').hidden=!sqft;});
if(document.getElementById('quotationForm')){quoteLines=(window.quoteInitialItems||[]).map(x=>({...x,mode:x.width_ft&&x.height_ft?'sqft':'fixed'}));if(window.quoteInitialDiscount){document.getElementById('quoteDiscountMode').value=window.quoteInitialDiscount.mode||'amount';document.getElementById('quoteDiscount').value=window.quoteInitialDiscount.value||0;}renderQuoteLines();}

// POS quick calculator (standalone; does not change cart totals)
let calcBuffer='0',calcStored=null,calcOperator=null,calcNewValue=false;
function calcRender(){const el=document.getElementById('calcDisplay');if(el)el.textContent=calcBuffer;}
function calcClear(){calcBuffer='0';calcStored=null;calcOperator=null;calcNewValue=false;calcRender();}
function calcInput(v){if(['+','−','×','÷'].includes(String(v))){calcStored=Number(calcBuffer);calcOperator=String(v);calcNewValue=true;return;}if(v==='.'&&calcBuffer.includes('.'))return;calcBuffer=calcNewValue?(v==='.'?'0.':String(v)):(calcBuffer==='0'&&v!=='.'?String(v):calcBuffer+String(v));calcNewValue=false;calcRender();}
function calcEquals(){if(calcStored===null||!calcOperator)return;const b=Number(calcBuffer);let r=calcOperator==='+'?calcStored+b:calcOperator==='−'?calcStored-b:calcOperator==='×'?calcStored*b:(b===0?'Error':calcStored/b);calcBuffer=typeof r==='number'&&Number.isFinite(r)?String(Math.round(r*1000000)/1000000):String(r);calcStored=null;calcOperator=null;calcNewValue=true;calcRender();}


// Premium theme picker: preview immediately; persist with the existing Settings save action.
(()=>{const picker=document.querySelector('select[name="theme"]');if(!picker)return;picker.addEventListener('change',()=>{document.body.dataset.theme=picker.value;});})();


// v2.12: refresh every dashboard card, chart and recent-sales row from live database data.
(()=>{
 const body=document.body;
 if(!body || body.dataset.page!=='dashboard') return;
 const byId=id=>document.getElementById(id);
 const peso=value=>'₱'+Number(value||0).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
 const setText=(id,value)=>{const el=byId(id);if(el)el.textContent=value;};
 const status=byId('dashboardLiveStatus');
 let busy=false;
 const formatUpdated=()=>new Intl.DateTimeFormat('en-PH',{hour:'numeric',minute:'2-digit',second:'2-digit',timeZone:'Asia/Manila'}).format(new Date());
 const formatDateTime=value=>{
  if(!value)return '—';
  const raw=String(value);
  const dt=new Date(raw.includes('T')?raw:raw.replace(' ','T')+'+08:00');
  if(Number.isNaN(dt.getTime()))return raw;
  return new Intl.DateTimeFormat('en-PH',{dateStyle:'medium',timeStyle:'short',timeZone:'Asia/Manila'}).format(dt);
 };
 const renderChart=items=>{
  const chart=byId('dashboardSalesChart');
  if(!chart || !Array.isArray(items))return;
  const max=Math.max(1,...items.map(x=>Number(x.amount)||0));
  const fragment=document.createDocumentFragment();
  items.forEach(item=>{
   const value=Number(item.amount)||0;
   const dateParts=String(item.date||'').split('-').map(Number);
   const dayDate=dateParts.length===3?new Date(dateParts[0],dateParts[1]-1,dateParts[2]):new Date();
   const col=document.createElement('div');col.className='bar-col';
   const amount=document.createElement('strong');amount.textContent=peso(value);
   const track=document.createElement('div');track.className='bar-track';
   const fill=document.createElement('div');fill.className='bar-fill';fill.style.height=Math.max(2,(value/max)*100)+'%';
   track.appendChild(fill);
   const label=document.createElement('small');label.textContent=new Intl.DateTimeFormat('en-PH',{weekday:'short',timeZone:'Asia/Manila'}).format(dayDate);
   col.append(amount,track,label);fragment.appendChild(col);
  });
  chart.replaceChildren(fragment);
 };
 const renderRecentSales=items=>{
  const tbody=byId('dashboardRecentSales');
  if(!tbody || !Array.isArray(items))return;
  const fragment=document.createDocumentFragment();
  if(!items.length){
   const tr=document.createElement('tr'),td=document.createElement('td');td.colSpan=5;td.className='empty';td.textContent='No records yet.';tr.appendChild(td);fragment.appendChild(tr);
  }else{
   items.forEach(item=>{
    const tr=document.createElement('tr');
    [item.receipt_no||'—',formatDateTime(item.created_at),peso(item.total),item.payment_method||'—',item.status||'—'].forEach(value=>{
     const td=document.createElement('td');td.textContent=String(value);tr.appendChild(td);
    });
    fragment.appendChild(tr);
   });
  }
  tbody.replaceChildren(fragment);
 };
 const refresh=async()=>{
  if(busy || document.visibilityState==='hidden')return;
  busy=true;
  const refreshButton=document.querySelector('[onclick="refreshDashboardNow()"]');
  if(refreshButton)refreshButton.disabled=true;
  try{
   const url=new URL('index.php',window.location.href);
   url.searchParams.set('page','dashboard_live_data');
   url.searchParams.set('_',String(Date.now()));
   const response=await fetch(url.toString(),{credentials:'same-origin',cache:'no-store',headers:{'Accept':'application/json','X-Requested-With':'XMLHttpRequest'}});
   if(!response.ok)throw new Error('HTTP '+response.status);
   const data=await response.json();
   if(!data || typeof data!=='object' || !Array.isArray(data.sales_by_day) || !Array.isArray(data.recent_sales))throw new Error('Invalid dashboard response');
   setText('todaySalesValue',peso(data.today_sales));
   setText('todaySalesCount',Number(data.today_transactions||0)+' completed transaction'+(Number(data.today_transactions)===1?'':'s')+' · live');
   setText('todayExpensesValue',peso(data.today_expenses));
   setText('monthSalesValue',peso(data.month_sales));
   setText('pendingJobsValue',Number(data.pending_jobs||0).toLocaleString('en-PH'));
   setText('cashOnHandValue',peso(data.cash_on_hand));
   setText('gcashBalanceValue',peso(data.gcash_balance));
   setText('bankBalanceValue',peso(data.bank_balance));
   setText('totalAvailableFundsValue',peso(data.total_available_funds));
   setText('pendingOnlineOrdersValue',Number(data.pending_online_orders||0).toLocaleString('en-PH'));
   renderChart(data.sales_by_day);
   renderRecentSales(data.recent_sales);
   if(status)status.textContent='Live database updated · '+formatUpdated()+' (Philippines time)';
   const dateChip=document.querySelector('.welcome .date-chip');
   if(dateChip && data.date){
    const [y,m,d]=String(data.date).split('-').map(Number);
    dateChip.textContent=new Intl.DateTimeFormat('en-PH',{weekday:'long',month:'long',day:'2-digit',year:'numeric',timeZone:'Asia/Manila'}).format(new Date(y,m-1,d));
   }
  }catch(error){
   if(status)status.textContent='Unable to refresh · showing last loaded data';
  }finally{
   busy=false;
   if(refreshButton)refreshButton.disabled=false;
  }
 };
 window.refreshDashboardNow=refresh;
 refresh();
 window.setInterval(refresh,15000);
 window.addEventListener('focus',refresh);
 window.addEventListener('pageshow',refresh);
 document.addEventListener('visibilitychange',()=>{if(document.visibilityState==='visible')refresh();});
})();


// v2.14: standalone legacy-customer billing statement item editor and balance preview.
(()=>{
 const form=document.getElementById('manualBillingForm');
 if(!form)return;
 const body=document.getElementById('billingItemRows');
 const template=document.getElementById('billingItemTemplate');
 const money=value=>'₱'+Number(value||0).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
 const num=el=>Math.max(0,Number(el?.value||0)||0);
 const addRow=()=>{if(!body||!template)return;body.appendChild(template.content.cloneNode(true));recalculate();};
 const recalculate=()=>{
  let subtotal=0;
  body?.querySelectorAll('.billing-item-row').forEach(row=>{
   const qty=num(row.querySelector('[name="item_qty[]"]'));
   const price=num(row.querySelector('[name="item_price[]"]'));
   const line=qty*price;subtotal+=line;
   const out=row.querySelector('.billing-line-total');if(out)out.textContent=money(line);
  });
  subtotal=Math.round(subtotal*100)/100;
  const discount=Math.min(subtotal,num(document.getElementById('billingDiscount')));
  const total=Math.max(0,subtotal-discount);
  const dp=num(document.getElementById('billingDownPayment'));
  const balance=Math.max(0,total-dp);
  const set=(id,val)=>{const el=document.getElementById(id);if(el)el.textContent=money(val);};
  set('billingSubtotal',subtotal);set('billingTotal',total);set('billingDownPaymentPreview',dp);set('billingBalance',balance);
 };
 document.getElementById('addBillingItem')?.addEventListener('click',addRow);
 body?.addEventListener('input',recalculate);
 form.querySelector('#billingDiscount')?.addEventListener('input',recalculate);
 form.querySelector('#billingDownPayment')?.addEventListener('input',recalculate);
 body?.addEventListener('click',event=>{
  const remove=event.target.closest('[data-remove-billing-item]');if(!remove)return;
  const rows=body.querySelectorAll('.billing-item-row');
  if(rows.length<=1){const row=rows[0];row.querySelectorAll('input').forEach(input=>{if(input.name==='item_qty[]')input.value='1';else input.value='';});}
  else remove.closest('tr')?.remove();
  recalculate();
 });
 window.prepareManualBillingStatement=()=>{
  const rows=[...(body?.querySelectorAll('.billing-item-row')||[])];
  let hasValid=false;
  for(const row of rows){
   const name=row.querySelector('[name="item_name[]"]')?.value.trim()||'';
   const description=row.querySelector('[name="item_description[]"]')?.value.trim()||'';
   const priceText=row.querySelector('[name="item_price[]"]')?.value.trim()||'';
   const qty=num(row.querySelector('[name="item_qty[]"]'));
   const price=num(row.querySelector('[name="item_price[]"]'));
   const touched=!!(name||description||priceText);
   if(!touched)continue;
   if(!name||qty<=0||price<=0){alert('Complete each item row with an item name, quantity above zero, and unit price above zero, or remove the unused row.');return false;}
   hasValid=true;
  }
  if(!hasValid){alert('Please add at least one item with a name, quantity, and unit price.');return false;}
  const totalText=document.getElementById('billingTotal')?.textContent||'₱0.00';
  const total=Number(totalText.replace(/[^0-9.]/g,''))||0;
  const dp=num(document.getElementById('billingDownPayment'));
  if(dp>total+0.001){alert('The downpayment cannot be greater than the total charges.');return false;}
  return confirm('Save this billing statement and calculate the balance after the previously received downpayment?');
 };
 window.prepareJobOrderBilling=()=>{
  const rows=[...(body?.querySelectorAll('.billing-item-row')||[])];
  let hasValid=false;
  for(const row of rows){
   const name=row.querySelector('[name=\"item_name[]\"]')?.value.trim()||'';
   const description=row.querySelector('[name=\"item_description[]\"]')?.value.trim()||'';
   const qtyText=row.querySelector('[name=\"item_qty[]\"]')?.value.trim()||'';
   const priceText=row.querySelector('[name=\"item_price[]\"]')?.value.trim()||'';
   const qty=num(row.querySelector('[name=\"item_qty[]\"]'));
   const price=num(row.querySelector('[name=\"item_price[]\"]'));
   const touched=!!(name||description||qtyText||priceText);
   if(!touched)continue;
   if(!name||qty<=0||price<=0){alert('Complete each item with a name, quantity above zero, and unit price above zero, or remove the unused row.');return false;}
   hasValid=true;
  }
  if(!hasValid){alert('Add at least one complete billed item.');return false;}
  const totalText=document.getElementById('billingTotal')?.textContent||'₱0.00';
  const total=Number(totalText.replace(/[^0-9.]/g,''))||0;
  const payments=num(document.getElementById('billingDownPayment'));
  if(payments>total+0.001){alert('The revised billing total cannot be lower than payments already received.');return false;}
  return confirm('Save the changes to this Existing Job Order Billing? Existing payments and Sales History will remain unchanged.');
 };
 recalculate();
})();

// v2.15: multi-line Job Order builder, matching standalone billing-statement entry.
(()=>{
 const form=document.getElementById('jobOrderForm');
 if(!form)return;
 const body=document.getElementById('jobItemRows');
 const template=document.getElementById('jobItemTemplate');
 const money=value=>'₱'+Number(value||0).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
 const num=el=>Math.max(0,Number(el?.value||0)||0);
 const set=(id,value)=>{const el=document.getElementById(id);if(el)el.textContent=money(value);};
 const recalculate=()=>{
  let subtotal=0;
  body?.querySelectorAll('.job-item-row').forEach(row=>{
   const qty=num(row.querySelector('[name="item_qty[]"]'));
   const price=num(row.querySelector('[name="item_price[]"]'));
   const line=qty*price;subtotal+=line;
   const out=row.querySelector('.job-line-total');if(out)out.textContent=money(line);
  });
  subtotal=Math.round(subtotal*100)/100;
  const discount=Math.min(subtotal,num(document.getElementById('jobDiscount')));
  const total=Math.max(0,subtotal-discount);
  const dp=num(document.getElementById('jobDownPayment'));
  set('jobSubtotal',subtotal);set('jobDiscountPreview',discount);set('jobGrandTotal',total);set('jobDownPaymentPreview',dp);set('jobBalancePreview',Math.max(0,total-dp));
 };
 const addRow=()=>{if(!body||!template)return;body.appendChild(template.content.cloneNode(true));recalculate();};
 document.getElementById('addJobItem')?.addEventListener('click',addRow);
 body?.addEventListener('input',recalculate);
 document.getElementById('jobDiscount')?.addEventListener('input',recalculate);
 document.getElementById('jobDownPayment')?.addEventListener('input',recalculate);
 body?.addEventListener('click',event=>{
  const remove=event.target.closest('[data-remove-job-item]');if(!remove)return;
  const rows=body.querySelectorAll('.job-item-row');
  if(rows.length<=1){const row=rows[0];row.querySelectorAll('input').forEach(input=>{if(input.name==='item_qty[]')input.value='1';else input.value='';});}
  else remove.closest('tr')?.remove();
  recalculate();
 });
 window.prepareJobOrder=()=>{
  const customerId=document.getElementById('jobCustomerSelect')?.value||'';
  const customerName=document.getElementById('jobCustomerName')?.value.trim()||'';
  if(!customerId&&!customerName){alert('Select a registered customer or enter the customer name.');return false;}
  let hasValid=false;
  for(const row of [...(body?.querySelectorAll('.job-item-row')||[])]){
   const name=row.querySelector('[name="item_name[]"]')?.value.trim()||'';
   const description=row.querySelector('[name="item_description[]"]')?.value.trim()||'';
   const priceText=row.querySelector('[name="item_price[]"]')?.value.trim()||'';
   const qty=num(row.querySelector('[name="item_qty[]"]'));
   const price=num(row.querySelector('[name="item_price[]"]'));
   const touched=!!(name||description||priceText);
   if(!touched)continue;
   if(!name||qty<=0||price<=0){alert('Complete each item row with an item name, quantity above zero, and unit price above zero, or remove the unused row.');return false;}
   hasValid=true;
  }
  if(!hasValid){alert('Please add at least one complete item or service.');return false;}
  const total=Number((document.getElementById('jobGrandTotal')?.textContent||'₱0').replace(/[^0-9.]/g,''))||0;
  const dp=num(document.getElementById('jobDownPayment'));
  if(dp>total+0.001){alert('The downpayment cannot be greater than the Job Order total.');return false;}
  return confirm('Create this complete Job Order with the listed services and payment details?');
 };
 recalculate();
})();
