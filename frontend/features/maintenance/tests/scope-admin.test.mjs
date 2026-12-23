import test from "node:test";
import assert from "node:assert/strict";
import {readFileSync} from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const scope={mode:"selected",version:4,company_ids:[3],editable:true,companies:[{id:3,name:"PT Example"},{id:5,name:"PT Other"}],history:[],company_history:[]};
function render({data=scope,loading=false,error="",mode,reason="Verified responsibility"}={}){
 let state=0;let captured;const calls=[];const effects=[];const exports={};const jsx=(type,props)=>({type,props});
 const code=ts.transpileModule(readFileSync(new URL("../../users/components/MaintenanceScopeEditor.tsx",import.meta.url),"utf8"),{compilerOptions:{module:ts.ModuleKind.CommonJS,target:ts.ScriptTarget.ES2022,jsx:ts.JsxEmit.ReactJSX}}).outputText;
 vm.runInNewContext(code,{exports,crypto:{randomUUID:()=>"safe-idempotency-key"},require(name){
  if(name==="react/jsx-runtime")return {jsx,jsxs:jsx};
  if(name==="react")return {useState(initial){const index=state++;return [index===1&&mode?mode:index===3?reason:initial,()=>{}];},useRef:()=>({current:null})};
  if(name==="@/lib/api")return {api:async(path,options)=>{calls.push({path,options});return {data:{}};}};
  if(name.endsWith("useApiData"))return {useApiData(path){effects.push(path);return {data,loading,error};}};
  if(name==="./AccessForm")return {AccessForm:props=>{captured=props;return jsx("form",props);}};
  for(const component of ["Button","Modal"])if(name.endsWith("/"+component))return {[component]:component};
  throw Error(name);
 }});
 function expand(node){if(Array.isArray(node))return node.map(expand);if(!node||typeof node!=="object")return node;if(typeof node.type==="function")return expand(node.type(node.props));return {...node,props:{...node.props,children:expand(node.props?.children)}};}
 const tree=expand(exports.MaintenanceScopeEditor({account:{id:8,name:"GA"},close(){},saved(){}}));
 const text=node=>Array.isArray(node)?node.map(text).join(" "):node&&typeof node==="object"?text(node.props?.children):typeof node==="string"||typeof node==="number"?String(node):"";
 return {form:captured,calls,effects,text:text(tree)};
}
test("scope editor loads exact user contract and shows selected real companies",()=>{
 const result=render();assert.equal(result.effects[0],"users/8/maintenance-scope");assert.match(result.text,/PT Example/);assert.match(result.text,/Tanpa pilihan/);assert.equal(result.form.disabled,false);
});
test("all companies hides choices, explains future companies and sends explicit audited mode",async()=>{
 const result=render({mode:"all"});assert.ok(!result.text.includes("PT Example"));assert.match(result.text,/termasuk PT baru/);
 await result.form.save();await result.form.save();
 const request=result.calls[0];assert.equal(request.path,"users/8/maintenance-scope");assert.equal(request.options.method,"PUT");assert.equal(request.options.body.mode,"all");assert.equal(request.options.body.company_ids.length,0);assert.equal(request.options.body.version,4);assert.equal(request.options.body.reason,"Verified responsibility");assert.equal(result.calls[1].options.body.idempotency_key,request.options.body.idempotency_key);
});
test("self, inactive and super-admin scopes are read-only; reason required",()=>{
 assert.equal(render({data:{...scope,editable:false}}).form.disabled,true);assert.equal(render({reason:""}).form.disabled,true);
});
test("loading and forbidden never render an editable stale scope",()=>{
 for(const options of [{loading:true},{error:"Forbidden"}]){const result=render(options);assert.equal(result.form,undefined);assert.ok(!result.text.includes("PT Example"));}
});
