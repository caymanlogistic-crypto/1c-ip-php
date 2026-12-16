'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const test=require('node:test');
const vm=require('node:vm');

const source=fs.readFileSync(require.resolve('../public/assets/workspace-ui.js'),'utf8');
const registry='/rental/document-schedule?month=2026-11&type=variable-2&flag=rented';

function dialog(direct=false){
  const attributes=new Set(direct?['data-rental-autopen']:[]);
  return {
    dataset:{rentalReturn:registry},open:false,hasAttribute:name=>attributes.has(name),
    setAttribute:name=>attributes.add(name),
    showModal(){this.open=true;},close(){this.open=false;},remove(){},
    querySelectorAll:()=>[],addEventListener(){},dispatchEvent(){}
  };
}

async function submitAndClose(refreshSucceeded){
  const original=dialog(true),replacement=dialog(),listeners={},assigned=[];
  const root={append(){}},workspace={isConnected:true,focus(){}};
  const form={
    dataset:{},closest:()=>original,hasAttribute:()=>false,querySelector:()=>null,getAttribute:()=>null
  };
  const submitter={getAttribute:()=>null};
  const document={
    activeElement:workspace,querySelector:()=>original,
    getElementById:id=>id==='workspace'?workspace:id==='dialog-root'?root:null,
    addEventListener:(type,fn)=>{listeners[type]=fn;}
  };
  const response={ok:true,headers:new Headers(refreshSucceeded?{'X-Rental-Refresh-URL':registry}:{}),text:async()=>''};
  vm.runInNewContext(source,{
    document,window:{addEventListener(){},RentalRegistry:{currentWorkspace:()=>registry,load:async()=>refreshSucceeded}},
    location:{href:'https://example.test'+registry+'&issue=1',origin:'https://example.test',assign:url=>assigned.push(url.pathname+url.search)},
    fetch:async()=>response,URL,CustomEvent:class {},FormData:class {get(){return null;}},
    DOMParser:class {parseFromString(){return {querySelector:()=>replacement};}}
  });
  listeners.submit({target:form,preventDefault(){},submitter});
  await new Promise(resolve=>setImmediate(resolve));
  assert.equal(replacement.open,true);
  const close={closest:()=>replacement};
  listeners.click({target:{closest:selector=>selector==='[data-rental-close]'?close:null},preventDefault(){}});
  return assigned;
}

test('closing a direct modal after the server replaces it returns to the filtered registry',async()=>{
  assert.deepEqual(await submitAndClose(false),[registry]);
});

test('closing a direct modal after a workspace refresh uses the refreshed registry',async()=>{
  assert.deepEqual(await submitAndClose(true),[]);
});
