// A separate top-layer dialog also works inside an open GIS editor.
export function confirmAction(title:string, message:string, action:string, danger=false):Promise<boolean>{
 return new Promise(resolve=>{
  const dialog=document.createElement('dialog')
  dialog.className='decision'
  dialog.setAttribute('role','alertdialog')
  dialog.setAttribute('aria-labelledby','decision-title')
  dialog.setAttribute('aria-describedby','decision-detail')
  const heading=document.createElement('h2'),detail=document.createElement('p')
  heading.id='decision-title';heading.textContent=title
  detail.id='decision-detail';detail.textContent=message
  const footer=document.createElement('footer')
  const cancel=document.createElement('button'),accept=document.createElement('button')
  cancel.textContent='Batal';cancel.autofocus=true
  accept.textContent=action;accept.className=danger?'danger':'primary'
  cancel.onclick=()=>dialog.close()
  accept.onclick=()=>dialog.close('confirmed')
  dialog.onclose=()=>{dialog.remove();resolve(dialog.returnValue==='confirmed')}
  footer.append(cancel,accept)
  dialog.append(heading,detail,footer)
  document.body.append(dialog)
  dialog.showModal()
 })
}