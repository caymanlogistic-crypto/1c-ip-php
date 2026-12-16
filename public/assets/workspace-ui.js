'use strict';
(() => {
  const navigation=document.getElementById('navigation');
  let menu=null;
  let lastControlRefresh=0;
  const notices=window.RentalNotices?.create({storage:window.localStorage,component:window.PlanexNotifications});
  const noticeBootstrap=document.getElementById('rental-notices-bootstrap');
  if(noticeBootstrap)notices?.update(JSON.parse(noticeBootstrap.textContent));
  window.addEventListener('rental:notices',event=>notices?.update(event.detail));
  const tones=['is-alert','is-warning','is-success','is-info'],colors=['red','yellow','green','blue'],labelSets=JSON.parse(navigation?.dataset.countLabels||'{}');
  const badgeValues=new WeakMap();
  function badges(link,counts,sub){
    const signature=JSON.stringify(counts||[]);
    if(badgeValues.get(link)===signature)return;
    link.querySelector(':scope > .nav-counts')?.remove();
    const box=document.createElement('span');
    box.className='nav-counts';
    const labels=labelSets[link.dataset.page]||labelSets.default||[];
    for(let i=0;i<4;i++){
      const n=Number(counts?.[i]??0);
      if(!Number.isSafeInteger(n)||n<=0)continue;
      const badge=document.createElement('span');
      badge.className=(sub?'sub-count':'nav-count')+' '+tones[i];
      badge.dataset.attention=colors[i];
      badge.setAttribute('aria-label',labels[i]+': '+n);
      badge.title=labels[i]+': '+n;
      badge.textContent=String(n);
      box.append(badge);
    }
    if(box.children.length){
      const chevron=link.querySelector('.nav-chevron');
      if(chevron)link.insertBefore(box,chevron);
      else link.append(box);
    }
    badgeValues.set(link,signature);
  }
  if(navigation?.dataset.userId&&window.UIMenuCounts){
    menu=window.UIMenuCounts.createController({
      intervalMs:2000,
      maxErrorIntervalMs:30000,
      projectId:'f6e21e3c-d974-4604-82fb-333da66559d2',surface:'php-rental',identityProvider:()=>navigation.dataset.userId,folderIds:[...navigation.querySelectorAll('[data-folder]')].map(el=>el.dataset.folder),readCounts:async({periodic=false}={})=>{
        // Frequent reads must not also run the payment-control write path every 2s.
        const refreshControl=!periodic||Date.now()-lastControlRefresh>=30000;
        const r=await fetch(refreshControl?'/api/menu-counts':'/api/menu-counts?control=read',{
          signal:AbortSignal.timeout(10000),
          headers:{
            Accept:'application/json'
          }
        });
        if(!r.ok||!r.headers.get('content-type')?.includes('application/json'))return null;
        const value=await r.json();
        if(refreshControl)lastControlRefresh=Date.now();
        notices?.update(value.notices);
        return value;
      },applyCounts:value=>{
        for(const link of navigation.querySelectorAll('[data-page]'))badges(link,value.pages?.[link.dataset.page],true);
        for(const link of navigation.querySelectorAll('[data-folder]'))badges(link,value.folders?.[link.dataset.folder],false);
      }
    });
    menu.mount(navigation).start();
  }
  const localURL=value=>{
    const url=new URL(value,location.href);
    if(url.origin!==location.origin)throw new Error('Недоступный адрес.');
    return url;
  };
  const parse=text=>new DOMParser().parseFromString(text,'text/html');
  const notify=(message,scope)=>window.PlanexNotifications?.show({
    tone:'danger',message,scope
  });
  let lastFocus=null,activeRental=null;
  const rentalStack=[],availabilityRequests=new WeakMap();
  function disposeRental(dialog){
    if(!dialog)return;
    window.RentalPickers?.destroy(dialog);
    window.UIDatePicker?.destroy(dialog);
    if(dialog.open)dialog.close();
    dialog.remove();
    if(activeRental===dialog)activeRental=null;
  }
  function closeRental(dialog){
    if(!dialog)return;
    const fallback=dialog.dataset.rentalReturn,autopen=dialog.hasAttribute('data-rental-autopen');
    disposeRental(dialog);
    if(rentalStack.length){
      const saved=rentalStack.pop();
      activeRental=saved.dialog;
      lastFocus=saved.lastFocus;
      activeRental.showModal();
      activeRental.dispatchEvent(new CustomEvent('rental:dialog-open',{bubbles:true}));
      const body=activeRental.querySelector('.modal-body');
      if(body)body.scrollTop=saved.scroll;
      saved.opener?.isConnected&&saved.opener.focus({
        preventScroll:true
      });
      return;
    }
    if(lastFocus?.isConnected)lastFocus.focus({
      preventScroll:true
    });
    if(autopen&&fallback)location.assign(localURL(fallback));
  }
  function showRentalNotices(dialog){
    if(!window.PlanexNotifications)return;
    for(const notice of dialog.querySelectorAll('[data-rental-transient-notice]')){
      const text=notice.querySelector('.alert-body-title').textContent;
      const detail=notice.querySelector('.alert-body-sub')?.textContent;
      window.PlanexNotifications.show({tone:notice.dataset.rentalTransientNotice,
        title:detail?text:undefined,message:detail||text,scope:notice});
      notice.hidden=true;
    }
  }
  function mountRental(dialog,opener,preserveParent=false){
    if(activeRental){
      if(preserveParent){
        const parent=activeRental;
        rentalStack.push({
          dialog:parent,opener,lastFocus,scroll:parent.querySelector('.modal-body')?.scrollTop||0
        });
        parent.close();
      }
      else disposeRental(activeRental);
    }
    lastFocus=opener?.isConnected?opener:document.activeElement;
    document.getElementById('dialog-root').append(dialog);
    activeRental=dialog;
    if(rentalStack.length){
      const dismiss=dialog.querySelector('[data-rental-dismiss]');
      if(dismiss)dismiss.textContent='Вернуться';
      dialog.querySelector('.modal-close[data-rental-close]')?.setAttribute('aria-label','Вернуться');
      for(const button of dialog.querySelectorAll('.modal-foot [data-rental-open]')){
        if(button.textContent.trim().startsWith('Вернуться'))button.hidden=true;
      }
    }
    dialog.addEventListener('cancel',event=>{
      event.preventDefault();
      closeRental(dialog);
    });
    dialog.showModal();
    dialog.dispatchEvent(new CustomEvent('rental:dialog-open',{bubbles:true}));
    showRentalNotices(dialog);
    window.PlanexInterfaceDesign?.mount(dialog);
    window.RentalPickers?.enhance(dialog);
    window.RentalPartyUI?.enhance(dialog);
  }
  async function openRental(value,opener,preserveParent=!!opener?.closest('dialog[data-rental-dialog]')){
    try{
      const response=await fetch(localURL(value),{
        headers:{
          'X-Requested-With':'ERP-Fetch'
        }
      });
      const doc=parse(await response.text());
      const dialog=doc.querySelector('dialog[data-rental-dialog]');
      if(!response.ok||!dialog)throw new Error(doc.querySelector('[role="alert"]')?.textContent.trim()||'Не удалось открыть форму. Обновите страницу и войдите снова.');
      mountRental(dialog,opener,preserveParent);
    }
    catch(error){
      notify(error.message);
    }
  }
  function createdParty(value,dialog){
    const parent=rentalStack.at(-1)?.dialog,select=parent?.querySelector('select[data-rental-picker="party"],select[name="party_id"]');
    if(!select||!/^\d+$/.test(String(value?.id))||typeof value.name!=='string')throw new Error('Не удалось вернуть контрагента в исходную форму.');
    let option=[...select.options].find(item=>item.value===String(value.id));
    if(!option){
      option=document.createElement('option');
      option.value=String(value.id);
      select.append(option);
    }
    option.textContent=value.name;
    option.dataset.name=value.name;
    option.dataset.description=typeof value.description==='string'?value.description:'';
    option.dataset.search=[value.name,option.dataset.description].join(' ');
    select.value=String(value.id);
    select.dispatchEvent(new Event('change',{
      bubbles:true
    }));
    window.RentalPickers?.refresh(parent);
    closeRental(dialog);
    select.nextElementSibling?.querySelector('.cs-trigger')?.focus({
      preventScroll:true
    });
  }
  async function refreshAvailability(form){
    const value=form.dataset.rentalAvailabilityUrl;
    if(!value)return;
    availabilityRequests.get(form)?.abort();
    if(form.hasAttribute('data-form-error-notification')&&!form.elements.namedItem('start_date')?.value)return;
    const abort=new AbortController();
    availabilityRequests.set(form,abort);
    try{
      const url=localURL(value);
      for(const [field,param]of [['start_date','start'],['end_date','end']])url.searchParams.set(param,form.elements.namedItem(field)?.value||'');
      const response=await fetch(url,{
        signal:abort.signal,headers:{
          Accept:'application/json'
        }
      });
      if(!response.ok)throw new Error('Не удалось обновить доступность помещений.');
      const data=await response.json();
      if(!Array.isArray(data.items)||data.items.length>5000)throw new Error('Некорректный ответ справочника помещений.');
      if(!form.isConnected)return;
      for(const select of form.querySelectorAll('select[data-rental-picker="room"],select[data-rental-object-picker]')){
        const selected=select.value;
        select.replaceChildren(new Option('Выберите помещение',''));
        for(const item of data.items){
          if(!/^\d+$/.test(String(item.id))||typeof item.name!=='string')throw new Error('Некорректная запись помещения.');
          const option=new Option(item.label||item.name,String(item.id));
          option.dataset.name=item.name;
          option.dataset.description=item.description||'';
          option.dataset.search=item.label||[item.name,item.description||''].join(' ');
          option.dataset.available=String(item.available===true);
          option.dataset.type=item.type||'';
          option.dataset.area=item.area??'';
          option.disabled=item.disabled===true;
          select.append(option);
        }
        select.value=selected;
        window.RentalPickers?.refresh(form);
      }
    }
    catch(error){
      if(error.name!=='AbortError')formError(form.closest('dialog'),error.message,form);
    }
  }
  function notifiesFormErrors(form){
    return form.hasAttribute('data-form-error-notification')||!!form.querySelector('[data-form-error-notification]');
  }
  function formError(dialog,message,form){
    if(notifiesFormErrors(form)){
      window.PlanexNotifications?.show({tone:'danger',message,scope:form});
      return;
    }
    let host=dialog.querySelector('[data-rental-form-error]');
    if(!host){
      host=document.createElement('div');
      host.dataset.rentalFormError='';
      host.className='form-alert alert-error';
      host.setAttribute('role','alert');
      const mark=document.createElement('span');
      mark.className='alert-mark';
      mark.setAttribute('aria-hidden','true');
      mark.textContent='×';
      const body=document.createElement('div');
      body.className='alert-body';
      const text=document.createElement('div');
      text.className='alert-body-title';
      body.append(text);
      host.append(mark,body);
      dialog.querySelector('.modal-body')?.prepend(host);
    }
    host.querySelector('.alert-body-title').textContent=message;
  }
  async function finishRental(value,savedInvoice,response){
    const destination=localURL(value);
    if(destination.pathname==='/rental/contract-packet-next'){
      location.assign(destination.href);
      return true;
    }
    const applied=await window.RentalRegistry.load(value,{
      completion:true,savedInvoice,response,preserve:!!response
    });
    if(!applied)return;
    if(activeRental){
      activeRental.removeAttribute('data-rental-autopen');
      disposeRental(activeRental);
    }
    while(rentalStack.length)disposeRental(rentalStack.pop().dialog);
    lastFocus=null;
    document.getElementById('workspace').focus({
      preventScroll:true
    });
    menu?.requestRefresh();
    return true;
  }
  async function submitRental(form,dialog,submitter){
    if(form.dataset.submitting)return;
    if(form.hasAttribute('data-rental-indexation-url') && form.dataset.indexationReady!=='true'){
      const message=form.querySelector('[data-rental-indexation-status]')?.textContent;
      formError(dialog,message||'Проверьте расчёт индексации.',form);
      return;
    }
    const data=new FormData(form,submitter);
    const creatingParty=data.get('action')==='party.save'&&data.get('id')==='0';
    const notifyErrors=notifiesFormErrors(form);
    if(notifyErrors)window.PlanexNotifications?.clear(form);
    let response,partySaved=false;
    form.dataset.submitting='true';
    const autoUpload=form.querySelector('[data-rental-upload-on-select]');
    const closingDraft=autoUpload?.dataset.rentalUploadOnSelect==='closing-agreement'
      ? dialog.querySelector('input[name="action"][value="closing.agreement"]')?.form : null;
    const scroll=autoUpload ? dialog.querySelector('.modal-body')?.scrollTop : null;
    const buttons=[...dialog.querySelectorAll('button[type="submit"]:enabled')];
    buttons.forEach(b=>b.disabled=true);
    try{
      const method=(submitter?.getAttribute('formmethod')||form.getAttribute('method')||'post').toUpperCase(),requestURL=localURL(submitter?.getAttribute('formaction')||form.getAttribute('action')||location.href);
      if(method==='GET'){
        for(const [key,value]of data)if(key!=='_csrf'&&typeof value==='string')requestURL.searchParams.append(key,value);
      }
      const workspaceURL=window.RentalRegistry.currentWorkspace();
      response=await fetch(requestURL,{
        method,body:method==='GET'?undefined:data,headers:{
          'X-Requested-With':'ERP-Fetch',
          'X-Rental-Workspace-URL':workspaceURL,
          'X-Rental-Completion-Fragment':'1'
        }
      });
      const type=response.headers.get('content-type')||'',completion=response.headers.get('X-Rental-Completion-URL');
      const refresh=response.headers.get('X-Rental-Refresh-URL'),savedInvoice=response.headers.get('X-Rental-Saved-Invoice');
      if(response.ok&&(response.headers.get('content-disposition')?.includes('attachment')||type.includes('application/pdf')||type.includes('application/vnd.openxmlformats'))){
        const blob=await response.blob();
        const url=URL.createObjectURL(blob);
        const link=document.createElement('a');
        link.href=url;
        const zipName=type.includes('application/zip')&&response.headers.get('content-disposition')?.match(/filename\*=UTF-8''([^;]+)/i);
        link.download=zipName?decodeURIComponent(zipName[1]):type.includes('application/zip')?'contract-templates.zip':type.includes('pdf')?'document.pdf':'document.docx';
        link.click();
        setTimeout(()=>URL.revokeObjectURL(url),1000);
        return;
      }
      if(response.ok&&completion&&!type.includes('application/json')){
        const fragment=response.headers.get('X-Rental-Completion-Fragment')==='1';
        await finishRental(completion,savedInvoice,fragment?response:undefined);
        return;
      }
      if(type.includes('application/json')){
        const result=await response.json();
        if(response.ok&&result.createdParty){
          if(activeRental!==dialog)return;
          partySaved=true;
          if(rentalStack.at(-1)?.opener?.matches('[data-rental-create-party]')){
            createdParty(result.createdParty,dialog);
            menu?.requestRefresh();
          }else{
            const directory=workspaceURL&&localURL(workspaceURL).pathname==='/rental/parties'?workspaceURL:'/rental/parties';
            if(!await finishRental(directory))throw new Error('Повторите сохранение, чтобы обновить справочник.');
            window.PlanexNotifications?.show({tone:'success',message:'Контрагент сохранён.'});
          }
          return;
        }
        if(response.ok&&completion){
          await finishRental(completion,savedInvoice);
          return;
        }
        throw new Error(result.message||'Не удалось сохранить форму.');
      }
      const doc=parse(await response.text());
      const replacement=doc.querySelector('dialog[data-rental-dialog]');
      if(response.status===409&&replacement&&response.headers.get('X-Rental-Form-Refreshed')==='1'){
        if(dialog.hasAttribute('data-rental-autopen'))replacement.setAttribute('data-rental-autopen','');
        mountRental(replacement,lastFocus);
        return;
      }
      if(!response.ok){
        const alert=doc.querySelector('[role="alert"]');
        const text=notifyErrors ? alert?.querySelector('.alert-body-title') || alert : alert;
        throw new Error(text?.textContent.trim()||'Не удалось сохранить. Проверьте доступ и повторите попытку.');
      }
      if(replacement){
        if(closingDraft){
          const fields=replacement.querySelector('input[name="action"][value="closing.agreement"]')?.form?.elements;
          if(fields){
            fields.signed_on.value=closingDraft.elements.signed_on.value;
            fields.legal_basis.value=closingDraft.elements.legal_basis.value;
            fields.confirmed.checked=false;
          }
        }
        const refreshed=refresh && await window.RentalRegistry.load(refresh,{completion:true,preserve:true,savedInvoice});
        if(!refreshed && dialog.hasAttribute('data-rental-autopen')) replacement.setAttribute('data-rental-autopen','');
        // A committed command replaces its obsolete navigation context.
        // Pure reads keep the original DOM, including unsaved fields, in rentalStack.
        while(rentalStack.length)disposeRental(rentalStack.pop().dialog);
        mountRental(replacement,lastFocus);
        if(autoUpload){
          const body=replacement.querySelector('.modal-body');
          if(body && scroll!=null)body.scrollTop=scroll;
          replacement.querySelector('[data-rental-upload-on-select]')?.focus({preventScroll:true});
        }
        menu?.requestRefresh();
        return;
      }
      const workspace=doc.querySelector('#workspace');
      if(!workspace)throw new Error('Сеанс завершён. Войдите снова.');
      dialog.removeAttribute('data-rental-autopen');
      closeRental(dialog);
      for(const root of document.querySelectorAll('#workspace [data-registry-id]'))window.PlanexRegistry?.unmount(root);
      document.getElementById('workspace').replaceChildren(...workspace.childNodes);
      for(const root of document.querySelectorAll('#workspace [data-registry-id]'))window.PlanexRegistry?.mount(root,{
        managedMarkup:root.hasAttribute('data-registry-managed-markup')
      });
      const url=localURL(response.url);
      history.replaceState(null,'',url.pathname+url.search);
      menu?.requestRefresh();
    }
    catch(error){
      let message=error.message;
      if(partySaved)message='Контрагент сохранён. '+message;
      else if(creatingParty&&(!response||response.ok||response.status>=500)){
        message='Не получено подтверждение сохранения контрагента. Повторите сохранение в этой же форме с теми же данными.';
      }
      formError(dialog,message,form);
      if(creatingParty&&!notifyErrors)dialog.querySelector('[data-rental-form-error]')?.scrollIntoView({block:'nearest'});
    }
    finally{
      delete form.dataset.submitting;
      buttons.forEach(b=>b.disabled=false);
    }
  }
  function total(form){
    const [fixedRub,fixedKopecks]=(form.querySelector('[data-rental-fixed-extra-total]')?.value||'0.00').split('.');
    let cents=BigInt(fixedRub)*100n+BigInt(fixedKopecks);
    for(const input of form.querySelectorAll('input[name^="term_amount["]')){
      const value=input.value.trim().replace(',','.');
      if(/^term_amount\[part_[a-f0-9]{64}\]$/.test(input.name)){
        if(!/^\d{1,16}(?:\.\d{1,12})?$/.test(value))continue;
        const [rub,fraction='']=value.split('.');
        cents+=BigInt(rub)*100n+BigInt(fraction.padEnd(2,'0').slice(0,2))+(fraction.length>2&&fraction[2]>='5'?1n:0n);
        continue;
      }
      if(!/^\d+(?:\.\d{0,2})?$/.test(value))continue;
      const [rub,fraction='']=value.split('.');
      cents+=BigInt(rub)*100n+BigInt(fraction.padEnd(2,'0'));
    }
    const rub=(cents/100n).toString(),fraction=(cents%100n).toString().padStart(2,'0');
    const field=form.querySelector('[name="amount"]');
    if(field)field.value=rub+'.'+fraction;
    const display=form.querySelector('[data-rental-contract-total]');
    if(display)display.textContent=(display.dataset.rentalTotalPrefix||'')+rub.replace(/\B(?=(\d{3})+(?!\d))/g,'\u00a0')+','+fraction+(display.hasAttribute('data-rental-total-prefix')?' ₽':'');
    const body=form.querySelector('[data-rental-terms]'),count=body?.querySelectorAll('input[name=\"objects[]\"]').length||0;
    for(const label of form.querySelectorAll('[data-rental-object-count]'))label.textContent=String(count);
    if(body&&!count&&!body.querySelector('[data-rental-empty-terms]')){
      const tr=document.createElement('tr'),td=document.createElement('td');
      tr.dataset.rentalEmptyTerms='';
      td.colSpan=body.closest('table').querySelectorAll('thead th').length||3;
      td.textContent='Помещения пока не добавлены.';
      tr.append(td);
      body.append(tr);
    }
  }
  function syncOccupiedBilling(section, contractEnd, showDateError=false){
    const checked=section.querySelector('[data-occupied-billing-check]').checked;
    const fields=section.querySelector('[data-occupied-billing-fields]');
    fields.hidden=!checked;
    for(const input of fields.querySelectorAll('input:not([type="hidden"])'))input.required=checked;
    const value=fields.querySelector('input[name$="[until]"]');
    const date=value?.type==='hidden'?value.closest('.field')?.querySelector('input[type="text"]'):value;
    const error=fields.querySelector('[data-occupied-billing-date-error]');
    if(!error||!date)return;
    const mismatch=!!(checked && value.value && contractEnd && value.value!==contractEnd);
    date.setCustomValidity(mismatch?error.textContent:'');
    error.hidden=!mismatch||!showDateError;
  }
  document.addEventListener('change',event=>{
    const form=event.target.closest('form[data-rental-contract-form]');
    const end=form?.elements.namedItem('end_date');
    if(end===event.target){
      for(const section of form.querySelectorAll('[data-occupied-billing]'))syncOccupiedBilling(section,end.value,true);
    }else{
      const section=event.target.closest('[data-occupied-billing]');
      if(section)syncOccupiedBilling(section,end?.value,true);
    }
  });
  window.addEventListener('submit',event=>{
    const form=event.target;
    if(!form.matches('form[data-rental-contract-form]')||event.submitter?.formNoValidate)return;
    const end=form.elements.namedItem('end_date');
    for(const section of form.querySelectorAll('[data-occupied-billing]'))syncOccupiedBilling(section,end?.value,true);
  },true);
  function addObject(form){
    const picker=form.querySelector('[data-rental-object-picker]'),option=picker?.selectedOptions[0],template=form.querySelector('template[data-rental-term-template]'),body=form.querySelector('[data-rental-terms]');
    if(!option||!template||!body||!/^\d+$/.test(option.value))return;
    if(window.RentalPickers?.allowsObjectType(form,option.dataset.type)===false){
      notify(form.dataset.rentalObjectTypeError,form);
      return;
    }
    if(option.disabled){
      notify('Помещение недоступно для выбранного периода.',form);
      return;
    }
    const id=option.value;
    if([...body.querySelectorAll('[name="objects[]"]')].some(input=>input.value===id)){
      notify('Объект уже добавлен.',form);
      return;
    }
    const fragment=template.content.cloneNode(true);
    const walker=document.createTreeWalker(fragment,NodeFilter.SHOW_TEXT);
    while(walker.nextNode())walker.currentNode.textContent=walker.currentNode.textContent.replaceAll('__ID__',id).replaceAll('__NAME__',option.dataset.name||option.textContent).replaceAll('__TYPE__',option.dataset.type||'');
    for(const el of fragment.querySelectorAll('*'))for(const attr of [...el.attributes])if(attr.value.includes('__ID__'))el.setAttribute(attr.name,attr.value.replaceAll('__ID__',id));
    for(const el of fragment.querySelectorAll('[data-rental-term-name]'))el.textContent=option.dataset.name||option.textContent;
    for(const el of fragment.querySelectorAll('[data-rental-term-type]'))el.textContent=option.dataset.type||'';
    for(const el of fragment.querySelectorAll('[data-rental-term-area]'))el.textContent=option.dataset.area||'—';
    for(const empty of body.querySelectorAll('[data-rental-empty-terms]'))empty.remove();
    if(form.hasAttribute('data-rental-addendum-form')){
      for(const [prefix,name] of [['term_start[','start_date'],['term_end[','end_date']]){
        const boundary=form.querySelector('[name="'+name+'"]')?.value||'';
        for(const input of fragment.querySelectorAll('input'))if(input.name.startsWith(prefix))input.value=boundary;
      }
    }
    body.append(fragment);
    total(form);
    if(form.hasAttribute('data-rental-single-object-type'))window.RentalPickers?.refresh(picker);
  }
  document.addEventListener('click',event=>{
    const folder=event.target.closest('[data-folder]');
    if(folder&&menu){
      event.preventDefault();
      menu.toggle(folder.dataset.folder);
      return;
    }
    const group=event.target.closest('[data-rental-toggle-group]');
    if(group){
      event.preventDefault();
      window.RentalRegistry.toggleGroup(group);
      return;
    }
    const nested=event.target.closest('[data-rental-nested-open]');
    if(nested){
      event.preventDefault();
      openRental(nested.dataset.rentalNestedOpen,nested,true);
      return;
    }
    const create=event.target.closest('[data-rental-create-party]');
    if(create){
      event.preventDefault();
      openRental(create.dataset.rentalCreateParty||create.dataset.rentalOpen||create.getAttribute('href'),create,true);
      return;
    }
    const open=event.target.closest('[data-rental-open]');
    if(open){
      event.preventDefault();
      openRental(open.dataset.rentalOpen||open.getAttribute('href'),open);
      return;
    }
    const close=event.target.closest('[data-rental-close]');
    if(close){
      event.preventDefault();
      closeRental(close.closest('dialog'));
      return;
    }
    const add=event.target.closest('[data-rental-add-object]');
    if(add){
      event.preventDefault();
      const form=add.closest('form');
      if(form)addObject(form);
      return;
    }
    const remove=event.target.closest('[data-rental-remove-object]');
    if(remove){
      event.preventDefault();
      const form=remove.closest('form');
      remove.closest('tr')?.remove();
      if(form){
        total(form);
        const picker=form.hasAttribute('data-rental-single-object-type')&&form.querySelector('[data-rental-object-picker]');
        if(picker)window.RentalPickers?.refresh(picker);
      }
    }
  });
  document.addEventListener('dblclick',event=>{
    const row=event.target.closest('[data-rental-url]');
    if(row&&!event.target.closest('a,button,input,select'))openRental(row.dataset.rentalUrl,row);
  });
  document.addEventListener('keydown',event=>{
    if(event.key==='Escape'){
      const close=activeRental?.querySelector('.ui-calendar [data-date-close]');
      if(close){
        event.preventDefault();
        event.stopImmediatePropagation();
        close.click();
      }
    }
  },true);
  document.addEventListener('keydown',event=>{
    const folder=event.target.closest('[data-folder]');
    if(folder&&event.key===' '&&menu){
      event.preventDefault();
      menu.toggle(folder.dataset.folder);
    }
    const row=event.target.closest('[data-rental-url]');
    if(row&&event.key==='Enter'&&event.target===row){
      event.preventDefault();
      openRental(row.dataset.rentalUrl,row);
    }
  });
  document.addEventListener('change',event=>{
    if(event.target.matches('[name=\"start_date\"],[name=\"end_date\"]')){
      const form=event.target.closest('form[data-rental-addendum-form],form[data-rental-availability-url]');
      if(form){
        if(form.hasAttribute('data-rental-addendum-form')){
          const start=event.target.name==='start_date',key=start?'rentalPeriodStart':'rentalPeriodEnd',prefix=start?'term_start[':'term_end[',previous=form.dataset[key]||'';
          for(const input of form.querySelectorAll('input'))if(input.name.startsWith(prefix)&&(input.value===previous||input.value===''))input.value=event.target.value;
          form.dataset[key]=event.target.value;
          window.UIDatePicker?.sync(form);
        }
        if(form.hasAttribute('data-rental-availability-url'))refreshAvailability(form);
      }
    }
    if(event.target.matches('[name="effective_date"]')){
      const form=event.target.closest('[data-rental-indexation-url]');
      if(form)refreshIndexation(form);
    }
  });
  const indexationRequests=new WeakMap();
  async function refreshIndexation(form){
    indexationRequests.get(form)?.abort();
    const controller=new AbortController();
    indexationRequests.set(form,controller);
    const status=form.querySelector('[data-rental-indexation-status]');
    const percent=form.elements.index_percent;
    const effective=form.elements.effective_date.value;
    form.dataset.indexationReady='false';
    status.classList.remove('is-error');
    if(!percent.validity.valid||!effective){
      status.textContent='Укажите дату вступления ДС в силу и процент индексации.';
      return;
    }
    status.textContent='Пересчитываем ставки…';
    try{
      const url=localURL(form.dataset.rentalIndexationUrl);
      url.searchParams.set('effective_date',effective);
      url.searchParams.set('index_percent',percent.value);
      const response=await fetch(url,{signal:controller.signal});
      const quote=await response.json();
      if(!response.ok)throw new Error(quote.message||'Не удалось получить ставки.');
      if(controller.signal.aborted||!form.isConnected)return;
      for(const row of form.querySelectorAll('[data-rental-term-id]')){
        const rate=quote.rates[row.dataset.rentalTermId];
        row.querySelector('[data-rental-indexation-base]').textContent=rate.display_base;
        row.querySelector('[data-unit-price]').value=rate.amount;
      }
      total(form);
      status.textContent='Исходные ставки на '+quote.basis_label+'.';
      form.dataset.indexationReady='true';
    }catch(error){
      if(controller.signal.aborted||!form.isConnected)return;
      for(const row of form.querySelectorAll('[data-rental-term-id]')){
        row.querySelector('[data-rental-indexation-base]').textContent='—';
        row.querySelector('[data-unit-price]').value='';
      }
      total(form);
      status.textContent=error.message;
      status.classList.add('is-error');
    }
  }
  document.addEventListener('input',event=>{
    if(event.target.matches('#legal-security-multiple input[name="multiple"]')){
      const field=event.target;
      const dialog=field.closest('dialog');
      const agreed=dialog.querySelector('#legal-handoff').elements.security_multiple.value;
      const matches=agreed!==''&&field.value===agreed;
      field.form.querySelector('button[type="submit"]').disabled=matches||!field.validity.valid||!/^(?:0|[1-9][0-9]*)$/.test(field.value);
      const transfer=dialog.querySelector('[data-legal-transfer-ready]');
      if(transfer)transfer.disabled=!matches;
    }
    if(event.target.name==='number' && event.target.form?.hasAttribute('data-rental-addendum-base')){
      const number=event.target.value.trim().replace(/^(?:ДС(?=\s|№|\d)\s*)?№?\s*/iu,'');
      const title=event.target.closest('dialog')?.querySelector('.modal-head > .modal-title');
      if(title)title.textContent=(number?'ДС №'+number:'Допсоглашение')+' '+event.target.form.dataset.rentalAddendumBase;
    }
    if(event.target.name==='index_percent'){
      const form=event.target.closest('[data-rental-indexation-url]');
      if(form)refreshIndexation(form);
    }
    if(event.target.matches('input[name^="term_amount["]')){
      const form=event.target.closest('form');
      if(form)total(form);
    }
  });
  document.addEventListener('change',event=>{
    const input=event.target;
    if(input.matches?.('input[type="file"][data-rental-upload-on-select]') && input.files.length){
      input.form?.requestSubmit();
      input.value='';
    }
  });
  document.addEventListener('submit',event=>{
    const dialog=event.target.closest('dialog[data-rental-dialog]');
    if(dialog){
      event.preventDefault();
      submitRental(event.target,dialog,event.submitter);
    }
  });
  const autopen=document.querySelector('dialog[data-rental-autopen]');
  if(autopen)mountRental(autopen,document.getElementById('workspace'));
})();
