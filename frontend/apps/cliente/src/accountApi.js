import axios from 'axios'
import { API_BASE_URL } from './api'

// Instância da CONTA do cliente (/client/*), com token próprio (pf_account_token).
// Separada da instância da mesa (pf_token): o fim da visita (pagamento,
// feedback) apaga o token da mesa, mas o cliente continua logado na conta.
const accountApi = axios.create({
  baseURL: API_BASE_URL,
  headers: {
    'Content-Type': 'application/json',
    'Accept': 'application/json',
  },
})

accountApi.interceptors.request.use((config) => {
  const token = localStorage.getItem('pf_account_token')
  if (token) {
    config.headers.Authorization = `Bearer ${token}`
  }
  return config
})

function clearAccount() {
  localStorage.removeItem('pf_account_token')
  localStorage.removeItem('pf_account_user')
  localStorage.removeItem('pf_account_restaurant')
}

// 401 = token da conta expirou ou foi revogado (troca de senha, gerente
// redefiniu o acesso). Limpa só a conta e manda para o login.
// 403 wallet_disabled = o restaurante desligou a carteira digital: sai da
// conta neste aparelho (o token continua válido para quando religar) e, se
// estava na área da conta, volta ao início com o aviso.
accountApi.interceptors.response.use(
  (response) => response,
  (error) => {
    var status = error.response?.status
    if (status === 401 && localStorage.getItem('pf_account_token')) {
      clearAccount()
      window.location.href = '/entrar'
    } else if (status === 403 && error.response.data?.wallet_disabled && localStorage.getItem('pf_account_token')) {
      clearAccount()
      if (/^\/(minha-conta|entrega)/.test(window.location.pathname)) {
        window.location.href = '/sem-mesa?aviso=carteira'
      }
    }
    return Promise.reject(error)
  }
)

export default accountApi
